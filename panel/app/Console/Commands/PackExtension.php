<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\InvalidExtension;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('extensions:pack
    {path : The directory of the extension}
    {--key= : The file with the signing key of the publisher}
    {--new-key : Create that file with a new key first}
    {--out=. : The directory for the package}')]
#[Description('Sign an extension and pack it as .proxext, for authors (docs/adr/0109 §7)')]
class PackExtension extends Command
{
    public function handle(ExtensionPackages $packages): int
    {
        [$path, $out, $file] = [$this->argument('path'), $this->option('out'), $this->option('key')];
        if (! is_string($path) || ! is_string($out) || ! is_dir($out) || ! is_string($file) || $file === '') {
            $this->components->error('Give the directory of the extension, --key and an existing --out directory.');

            return self::FAILURE;
        }
        if ($this->option('new-key')) {
            $mask = umask(0077);
            $handle = @fopen($file, 'x');
            umask($mask);
            if ($handle === false) {
                $this->components->error("Could not create {$file}. An existing key is never replaced.");

                return self::FAILURE;
            }
            fwrite($handle, base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))."\n");
            fclose($handle);
            $this->components->warn("New signing key in {$file}. Keep it secret and back it up: updates need the same key.");
        }

        try {
            $partial = rtrim($out, '/\\').'/.pack-'.bin2hex(random_bytes(6));
            ['package' => $package, 'skipped' => $skipped] = $packages->pack(rtrim($path, '/\\'), (string) base64_decode(trim((string) @file_get_contents($file)), true), $partial);
        } catch (InvalidExtension $e) {
            array_map($this->components->error(...), $e->problems);

            return self::FAILURE;
        }
        $target = rtrim($out, '/\\')."/{$package->manifest->id}-{$package->manifest->version}.proxext";
        if (is_file($target)) {
            unlink($partial);
            $this->components->error("{$target} exists. A changed extension needs a higher version.");

            return self::FAILURE;
        }
        rename($partial, $target);

        foreach ($skipped as $name) {
            $this->components->twoColumnDetail($name, 'left out');
        }
        $this->components->info("Packed {$target}.");
        $this->components->twoColumnDetail('Publisher', $package->manifest->publisher);
        $this->components->twoColumnDetail('Package digest', $package->digest);
        $this->components->twoColumnDetail('Key fingerprint', $package->fingerprint());

        return self::SUCCESS;
    }
}
