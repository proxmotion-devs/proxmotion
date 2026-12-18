<?php

declare(strict_types=1);

namespace App\Domain\Apps;

use App\Enums\AppRecipeVersionStatus;
use App\Models\AppRecipe;
use App\Models\AppRecipeVersion;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\TextDiff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;

/**
 * The admin recipe editor (docs/adr/0018): custom apps, copies, one draft
 * per app and publishing it as a new version. Bundled apps are edited in
 * place: their versions are numbered after the bundled one they started
 * from (1.2.1-local.1), a later package keeps new bundled versions for later, and
 * revert() goes back to the bundled recipe.
 * Published and archived versions never change; installations keep theirs.
 * Every change is audited with a diff against the published version.
 */
final readonly class RecipeEditor
{
    /** Paths a recipe file may have (recipe-v2.schema.json, $defs/script). */
    public const FILE_PATH = '/\A[a-z0-9][a-z0-9_-]*(\/[a-z0-9][a-z0-9_-]*)*\.(sh|ps1)\z/';

    public const SLUG = '/\A[a-z0-9][a-z0-9-]{1,48}[a-z0-9]\z/';

    /** At most this much diff text is kept in one audit log entry. */
    public const MAX_DIFF_BYTES = 65536;

    public function __construct(private RecipeLoader $loader) {}

    /**
     * A new custom app with a draft made from the recipe skeleton.
     *
     * @throws ValidationException for an unusable slug or name
     */
    public function create(string $slug, string $name, User $admin, ?string $ipAddress, string $platform = 'linux'): AppRecipe
    {
        $this->ensureFree($slug, $name);
        $skeleton = RecipeSkeleton::files($slug, $name, $platform);
        /** @var array<string, mixed> $definition */
        $definition = (array) Yaml::parse($skeleton['recipe.yaml']);
        $files = array_filter($skeleton, fn (string $path) => preg_match(self::FILE_PATH, $path) === 1, ARRAY_FILTER_USE_KEY);

        $app = DB::transaction(function () use ($slug, $name, $definition, $files) {
            $app = (new AppRecipe)->forceFill(['slug' => $slug, 'source' => AppRecipe::SOURCE_CUSTOM, 'name' => $name, 'category' => (string) ($definition['category'] ?? 'web'), 'is_active' => true]);
            $app->save();
            $this->storeDraft($app, null, $definition, $files);

            return $app;
        });

        AuditLog::record('app.created', $admin, $app, ['app' => $slug], $ipAddress);

        return $app;
    }

    /**
     * A new custom app copied from any version of another app (bundled or
     * custom); it starts as a draft 1.0.0 with the same recipe and scripts.
     *
     * @throws ValidationException for an unusable slug or name
     */
    public function copy(AppRecipeVersion $source, string $slug, string $name, User $admin, ?string $ipAddress): AppRecipe
    {
        $this->ensureFree($slug, $name);
        $definition = $source->definition;

        $app = DB::transaction(function () use ($source, $slug, $name, $definition) {
            $app = (new AppRecipe)->forceFill([
                'slug' => $slug,
                'source' => AppRecipe::SOURCE_CUSTOM,
                'name' => $name,
                'category' => (string) ($definition['category'] ?? 'web'),
                'is_active' => true,
                'copied_from_version_id' => $source->id,
            ]);
            $app->save();
            $this->storeDraft($app, '1.0.0', array_replace($definition, ['name' => $name]), $source->files);

            return $app;
        });

        AuditLog::record('app.copied', $admin, $app, ['app' => $slug, 'from' => $source->app->slug.'@'.$source->version], $ipAddress);

        return $app;
    }

    /**
     * Save the app's draft (created from the published version when there is
     * none). An invalid draft is saved too; errors() lists what to fix.
     *
     * @param  array<string, mixed>  $definition  recipe.yaml as a mapping
     * @param  array<array-key, mixed>  $files  scripts and includes by path
     *
     * @throws ValidationException for file paths or sizes the recipe format refuses
     */
    public function saveDraft(AppRecipe $app, array $definition, array $files, User $admin, ?string $ipAddress, string $action = 'app.draft_saved'): AppRecipeVersion
    {
        $files = $this->cleanFiles($files);

        $draft = DB::transaction(fn () => $this->storeDraft($app, $app->draft()?->version, $definition, $files));

        AuditLog::record($action, $admin, $app, [
            'app' => $app->slug,
            'version' => $draft->version,
            'diff' => $this->diff($app->latestVersion, $draft->definition, $draft->files),
        ], $ipAddress);

        return $draft;
    }

    /**
     * A new custom app from an imported recipe (RecipeArchive): a draft
     * 1.0.0 with its definition and files, under the recipe's slug and name
     * unless others are given.
     *
     * @param  array<string, mixed>  $definition  recipe.yaml as a mapping
     * @param  array<array-key, mixed>  $files
     *
     * @throws ValidationException for an unusable slug or name, or files the format refuses
     */
    public function import(array $definition, array $files, ?string $slug, ?string $name, User $admin, ?string $ipAddress): AppRecipe
    {
        $slug = $slug ?: (is_string($definition['slug'] ?? null) ? $definition['slug'] : '');
        $name = $name ?: (is_string($definition['name'] ?? null) ? $definition['name'] : '');
        $this->ensureFree($slug, $name);
        $files = $this->cleanFiles($files);

        $app = DB::transaction(function () use ($slug, $name, $definition, $files) {
            $app = (new AppRecipe)->forceFill(['slug' => $slug, 'source' => AppRecipe::SOURCE_CUSTOM, 'name' => $name, 'category' => is_string($definition['category'] ?? null) ? $definition['category'] : 'web', 'is_active' => true]);
            $app->save();
            $this->storeDraft($app, '1.0.0', array_replace($definition, ['name' => $name]), $files);

            return $app;
        });

        $draft = $app->draft();
        AuditLog::record('app.imported', $admin, $app, ['app' => $slug, 'version' => $draft?->version, 'diff' => $draft === null ? '' : $this->diff(null, $draft->definition, $draft->files)], $ipAddress);

        return $app;
    }

    /**
     * What keeps the draft from being published, or an empty list.
     *
     * @return list<string>
     */
    public function errors(AppRecipeVersion $draft): array
    {
        try {
            $this->loader->validate($draft->app->slug, $draft->definition, $draft->files);
        } catch (RecipeInvalid $e) {
            return $e->errors;
        }

        return [];
    }

    /**
     * @throws RecipeEditRefused when there is no draft
     */
    public function discardDraft(AppRecipe $app, User $admin, ?string $ipAddress): void
    {
        $draft = $app->draft() ?? throw new RecipeEditRefused('This app has no draft.');

        if ($app->latestVersion === null) {
            throw new RecipeEditRefused('The draft of an app that was never published cannot be discarded; delete the app instead.');
        }

        $draft->delete();
        AuditLog::record('app.draft_discarded', $admin, $app, ['app' => $app->slug], $ipAddress);
    }

    /**
     * Publish the draft as the app's new version: the next version after
     * every earlier one (patch, minor or major; a bundled app's next
     * -local.N), offered to new installations at once. The previously
     * published version is archived.
     *
     * @param  'patch'|'minor'|'major'  $bump
     *
     * @throws RecipeEditRefused when there is no draft
     * @throws RecipeInvalid when the draft does not validate
     */
    public function publish(AppRecipe $app, string $bump, User $admin, ?string $ipAddress): AppRecipeVersion
    {
        $draft = $app->draft() ?? throw new RecipeEditRefused('This app has no draft.');
        $version = $app->isCustom() ? self::bump($this->versionsOf($app), $bump) : $this->localVersion($app);
        $definition = array_replace($draft->definition, ['slug' => $app->slug, 'version' => $version]);

        ['recipe' => $recipe, 'files' => $files] = $this->loader->validate($app->slug, $definition, $draft->files);
        $previous = $app->latestVersion;

        DB::transaction(function () use ($app, $draft, $recipe, $files, $version, $previous, $admin) {
            $draft->forceFill([
                'version' => $version,
                'format' => $recipe->format,
                'definition' => $recipe->definition,
                'files' => $files,
                'checksum' => RecipeSynchronizer::checksum($recipe, $files),
                'status' => AppRecipeVersionStatus::Published,
                'origin' => AppRecipeVersion::ORIGIN_LOCAL,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ])->save();

            $previous?->forceFill(['status' => AppRecipeVersionStatus::Archived])->save();
            $app->forceFill(['latest_version_id' => $draft->id, 'name' => $recipe->name, 'category' => $recipe->category])->save();
        });

        AuditLog::record('app.published', $admin, $app, [
            'app' => $app->slug,
            'version' => $version,
            'previous' => $previous?->version,
            'diff' => $this->diff($previous, $draft->definition, $draft->files),
        ], $ipAddress);

        return $draft->refresh();
    }

    /**
     * Go back from an administrator's edit of a bundled app to the newest
     * bundled version (docs/adr/0018 §2); the draft is dropped. Installations
     * keep the version they were installed with.
     *
     * @throws RecipeEditRefused for a custom app or one that was not edited
     */
    public function revert(AppRecipe $app, User $admin, ?string $ipAddress): AppRecipeVersion
    {
        if ($app->isCustom() || ! $app->isModified()) {
            throw new RecipeEditRefused('Only an edited bundled app can go back to its bundled recipe.');
        }

        $upstream = $app->latestUpstream() ?? throw new RecipeEditRefused('This app has no bundled version to go back to.');
        $previous = $app->latestVersion;
        $recipe = $upstream->recipe();

        DB::transaction(function () use ($app, $upstream, $previous, $recipe) {
            $app->draft()?->delete();
            $previous?->forceFill(['status' => AppRecipeVersionStatus::Archived])->save();
            $upstream->forceFill(['status' => AppRecipeVersionStatus::Published])->save();
            $app->forceFill(['latest_version_id' => $upstream->id, 'name' => $recipe->name, 'category' => $recipe->category])->save();
        });

        AuditLog::record('app.reverted', $admin, $app, [
            'app' => $app->slug,
            'version' => $upstream->version,
            'previous' => $previous?->version,
            'diff' => $this->diff($previous, $upstream->definition, $upstream->files),
        ], $ipAddress);

        return $upstream->refresh();
    }

    /**
     * Delete a custom app that was never installed, with all its versions.
     * Trial installations that are gone (docs/adr/0018 §7) go with it.
     *
     * @throws RecipeEditRefused for a bundled app or one with installations
     */
    public function delete(AppRecipe $app, User $admin, ?string $ipAddress): void
    {
        $this->ensureCustom($app);

        if ($app->inUse()) {
            throw new RecipeEditRefused('This app has installations; deactivate it instead.');
        }

        // Billing systems still sell the right to install it (docs/adr/0019).
        if ($app->entitlements()->active()->exists()) {
            throw new RecipeEditRefused('Servers have the right to install this app; revoke it or deactivate the app instead.');
        }

        DB::transaction(fn () => $app->deleteWithHistory());

        AuditLog::record('app.deleted', $admin, null, ['app' => $app->slug], $ipAddress);
    }

    /**
     * The next version after $existing, e.g. 1.2.3 → 1.2.4 (patch), 1.3.0, 2.0.0.
     *
     * @param  list<string>  $existing
     * @param  'patch'|'minor'|'major'  $bump
     */
    public static function bump(array $existing, string $bump): string
    {
        $highest = null;

        foreach ($existing as $version) {
            if (preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 && ($highest === null || version_compare($version, $highest, '>'))) {
                $highest = $version;
            }
        }

        // Only trial copies ("1.0.0-trial.1") or none: the first release.
        if ($highest === null) {
            return '1.0.0';
        }

        [$major, $minor, $patch] = array_map('intval', explode('.', $highest));

        return match ($bump) {
            'major' => ($major + 1).'.0.0',
            'minor' => $major.'.'.($minor + 1).'.0',
            default => $major.'.'.$minor.'.'.($patch + 1),
        };
    }

    /**
     * The next version of an administrator's edit of a bundled app: the
     * newest bundled version with -local.N, e.g. 1.2.1-local.2. It sorts
     * before 1.2.1, so a newer bundled release is recognised as newer.
     */
    private function localVersion(AppRecipe $app): string
    {
        $upstream = $app->latestUpstream();
        $base = $upstream !== null ? $upstream->version : '1.0.0';
        $highest = 0;

        foreach ($this->versionsOf($app) as $version) {
            if (preg_match('/^'.preg_quote($base, '/').'-local\.(\d+)$/', $version, $match) === 1) {
                $highest = max($highest, (int) $match[1]);
            }
        }

        return $base.'-local.'.($highest + 1);
    }

    /**
     * Version numbers the app has used, drafts aside.
     *
     * @return list<string>
     */
    private function versionsOf(AppRecipe $app): array
    {
        return array_values(array_map(
            fn (AppRecipeVersion $version) => $version->version,
            $app->versions()->where('status', '!=', AppRecipeVersionStatus::Draft)->get(['id', 'version'])->all(),
        ));
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, string>  $files
     */
    private function storeDraft(AppRecipe $app, ?string $version, array $definition, array $files): AppRecipeVersion
    {
        $draft = $app->draft();
        $version ??= $app->isCustom() ? self::bump($this->versionsOf($app), 'patch') : $this->localVersion($app);
        // The slug is the app's; the version is set when publishing.
        $definition = array_replace($definition, ['slug' => $app->slug, 'version' => $version]);

        $draft ??= (new AppRecipeVersion)->forceFill(['app_recipe_id' => $app->id, 'status' => AppRecipeVersionStatus::Draft, 'origin' => AppRecipeVersion::ORIGIN_LOCAL]);
        $draft->forceFill([
            'version' => $version,
            'format' => (int) ($definition['format'] ?? 1),
            'definition' => $definition,
            'files' => $files,
            'checksum' => hash('sha256', json_encode([$definition, $files], JSON_THROW_ON_ERROR)),
        ])->save();

        return $draft;
    }

    /**
     * @param  array<array-key, mixed>  $files
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    private function cleanFiles(array $files): array
    {
        $clean = [];
        $errors = [];

        foreach ($files as $path => $content) {
            $path = (string) $path;

            if (preg_match(self::FILE_PATH, $path) !== 1 || str_contains($path, '..')) {
                $errors['files'][] = __('The file name :path is not allowed (lower-case letters, digits, dashes, folders, ending in .sh or .ps1).', ['path' => Str::limit($path, 80)]);

                continue;
            }

            if (AppGuest::isReservedPath($path)) {
                $errors['files'][] = __("The file name :path is reserved for the panel's own scripts.", ['path' => $path]);

                continue;
            }

            if (! is_string($content)) {
                $errors['files'][] = __('The file :path has no text.', ['path' => $path]);

                continue;
            }

            // Bash scripts need LF; Windows PowerShell scripts keep CRLF.
            $lf = str_replace(["\r\n", "\r"], "\n", $content);
            $clean[$path] = str_ends_with($path, '.ps1') ? str_replace("\n", "\r\n", $lf) : $lf;
        }

        if (count($clean) > 50) {
            $errors['files'][] = __('A recipe can have at most 50 files.');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        ksort($clean);

        return $clean;
    }

    /**
     * @throws ValidationException
     */
    private function ensureFree(string $slug, string $name): void
    {
        $errors = [];

        if (preg_match(self::SLUG, $slug) !== 1) {
            $errors['slug'][] = __('The slug must have 3 to 50 lower-case letters, digits and dashes, and start and end with a letter or digit.');
        } elseif (AppRecipe::query()->where('slug', $slug)->exists() || in_array($slug, $this->loader->slugs(), true)) {
            $errors['slug'][] = __('This slug is already used by another app.');
        }

        if (trim($name) === '' || mb_strlen($name) > 80) {
            $errors['name'][] = __('The name must have 1 to 80 characters.');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @throws RecipeEditRefused
     */
    private function ensureCustom(AppRecipe $app): void
    {
        if (! $app->isCustom()) {
            throw new RecipeEditRefused('Bundled apps cannot be deleted; deactivate the app instead.');
        }
    }

    /**
     * The diff between two stored versions (either may be the draft), for the editor's history.
     */
    public function diffBetween(?AppRecipeVersion $from, AppRecipeVersion $to): string
    {
        return $this->diff($from, $to->definition, $to->files);
    }

    /**
     * The diff of recipe.yaml and every file against a version (or against nothing).
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, string>  $files
     */
    private function diff(?AppRecipeVersion $base, array $definition, array $files): string
    {
        $old = $base === null ? [] : ['recipe.yaml' => self::yaml($base->definition)] + $base->files;
        $new = ['recipe.yaml' => self::yaml($definition)] + $files;
        $diff = '';

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $path) {
            $diff .= TextDiff::unified($old[$path] ?? '', $new[$path] ?? '', $path);
        }

        // Cut on a character boundary: the diff goes into the audit log's JSON.
        $diff = mb_scrub($diff, 'UTF-8');

        return strlen($diff) > self::MAX_DIFF_BYTES ? mb_strcut($diff, 0, self::MAX_DIFF_BYTES, 'UTF-8')."\n… (diff cut at 64 KiB)\n" : $diff;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private static function yaml(array $definition): string
    {
        // The version changes with every publish; leave it out so the diff shows real changes.
        unset($definition['version']);

        return Yaml::dump($definition, 6, 4);
    }
}
