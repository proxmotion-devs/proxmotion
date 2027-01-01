<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use FilesystemIterator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Runs an extension in a PHP process of its own (docs/adr/0109 §3). The process
 * loads no php.ini and no shared extension, gets an empty environment, reads only
 * its own directory, and knows only the functions listed here: no network, files,
 * commands or database. What it needs from its device it asks this side for.
 */
final class ExtensionProcess
{
    public const int MAX_ANSWER = 2097152;

    private const int MAX_LINE = 8388608;

    private const int MAX_REQUESTS = 300;

    /** For one answer; an extension asks for more than 20 where it knows a slow page. */
    private const int MAX_REQUEST_SECONDS = 120;

    /** The extensions of PHP that are always built in and touch nothing outside the process. */
    private const array WHOLE = ['Core', 'json', 'pcre', 'date', 'hash', 'random', 'SPL'];

    /** Filesystem classes inside SPL/standard that extensions have no need for. */
    private const array DENIED_CLASSES = [
        'Directory', 'DirectoryIterator', 'FilesystemIterator', 'GlobIterator',
        'RecursiveDirectoryIterator', 'SplFileInfo', 'SplFileObject', 'SplTempFileObject',
    ];

    /** What an extension may use of PHP's standard functions. Everything else does not exist there. */
    private const string FUNCTIONS = 'krsort ksort count sizeof natsort natcasesort asort arsort sort rsort usort uasort uksort end prev next reset current key min max '
        .'array_walk array_walk_recursive in_array array_search compact array_fill array_fill_keys range array_pop array_shift array_unshift array_push array_splice array_slice '
        .'array_merge array_merge_recursive array_replace array_replace_recursive array_keys array_key_first array_key_last array_values array_count_values array_column array_reverse '
        .'array_pad array_flip array_change_key_case array_unique array_intersect_key array_intersect array_intersect_assoc array_uintersect array_intersect_ukey array_diff_key array_diff array_diff_assoc '
        .'array_udiff array_diff_ukey array_multisort array_sum array_product array_reduce array_filter array_map array_key_exists key_exists array_chunk array_combine array_is_list array_find array_find_key array_any array_all '
        .'base64_encode base64_decode ip2long long2ip inet_ntop inet_pton call_user_func call_user_func_array crc32 md5 sha1 hrtime microtime bin2hex hex2bin strspn strcspn trim rtrim ltrim chop wordwrap '
        .'explode implode join strtok strtoupper strtolower stristr strstr strchr strpos stripos strrpos strripos strrchr str_contains str_starts_with str_ends_with chunk_split substr substr_replace '
        .'ord chr ucfirst lcfirst ucwords strtr strrev similar_text addcslashes addslashes stripslashes str_replace str_ireplace nl2br strip_tags parse_str str_getcsv str_repeat count_chars '
        .'strnatcmp strnatcasecmp substr_count str_pad sscanf str_split strpbrk substr_compare htmlspecialchars htmlspecialchars_decode html_entity_decode htmlentities '
        .'sprintf vsprintf http_build_query levenshtein abs ceil floor round sin cos tan asin acos atan atan2 pi is_finite is_nan intdiv is_infinite pow exp log log10 sqrt hypot '
        .'bindec hexdec octdec decbin decoct dechex base_convert number_format fmod fdiv pack unpack gettype get_debug_type settype intval floatval doubleval boolval strval '
        .'is_null is_resource is_bool is_int is_integer is_long is_float is_double is_numeric is_string is_array is_object is_scalar is_callable is_iterable is_countable '
        .'parse_url urlencode urldecode rawurlencode rawurldecode var_export version_compare fgets fwrite fflush ob_start';

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $state
     *
     * @throws ExtensionFailure
     */
    public function collect(string $directory, ExtensionManifest $manifest, DeviceTransport $device, array $settings = [], array $state = []): Observation
    {
        if ($manifest->scheme === null) {
            throw new InvalidExtension(['This extension has no devices.']);
        }

        return Observation::check($this->run($directory, $manifest, $device, [
            'settings' => (object) $settings, 'state' => (object) $state, 'now' => now()->getTimestamp(),
        ]));
    }

    /**
     * @param  array{name: string, manage: bool, params: array<string, string>}  $route
     * @return array{status: int, data: mixed}
     */
    public function call(string $directory, ExtensionManifest $manifest, ModuleBroker $services, array $route, string $method, mixed $body): array
    {
        if (! ($manifest->module?->accepts($route['name'], $body) ?? false)) {
            throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The module request does not match its input schema.');
        }
        $answer = $this->run($directory, $manifest, $services, [
            'module' => ['name' => $route['name'], 'method' => $method, 'params' => $route['params'], 'body' => $body],
        ]);
        $status = $answer['status'] ?? null;
        if (! is_int($status) || $status < 200 || $status > 599 || ! array_key_exists('data', $answer)) {
            throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The module gave an invalid answer.');
        }

        return ['status' => $status, 'data' => $answer['data']];
    }

    /**
     * @param  array<string, mixed>  $start
     * @return array<mixed>
     */
    private function run(string $directory, ExtensionManifest $manifest, DeviceTransport|ModuleBroker $service, array $start): array
    {
        $module = $service instanceof ModuleBroker;
        $deadline = hrtime(true) + ($module ? 15 : $manifest->timeoutSeconds) * 1_000_000_000;
        $directory = realpath($directory) ?: throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The files of the extension are missing.');
        // Passed as code, so that the extension cannot reach the file itself.
        $runtime = substr((string) file_get_contents(resource_path('extensions/runtime.php')), strlen('<?php'));
        $php = self::php();
        // Even an explicit include in the extension cannot load a file from ui/.
        $source = $manifest->module === null ? $directory : $directory.'/src';
        ['functions' => $disabledFunctions, 'classes' => $disabledClasses] = self::restrictions($php);
        $process = proc_open([
            $php, '-n', '-d', 'open_basedir='.$source.DIRECTORY_SEPARATOR, '-d', 'allow_url_fopen=0', '-d', 'memory_limit=64M',
            '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'date.timezone=UTC', '-d', 'opcache.enable_cli=0',
            '-d', 'disable_functions='.$disabledFunctions, '-d', 'disable_classes='.$disabledClasses, '-r', $runtime,
        ], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $source, []);
        if (! is_resource($process)) {
            throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The panel could not start the extension.');
        }

        array_map(fn ($pipe) => stream_set_blocking($pipe, false), $pipes);
        $buffer = $errors = '';
        try {
            $this->write($pipes[0], [
                'directory' => $directory, 'namespace' => $manifest->namespace, 'files' => self::sources($directory),
                ...$start,
            ], $deadline);
            $requests = 0;
            $feedRead = false;
            while (true) {
                $message = $this->read($pipes, $buffer, $errors, $deadline, $module ? self::MAX_ANSWER : self::MAX_LINE);
                if (is_array($message['result'] ?? null)) {
                    return $message['result'];
                }
                if ($service instanceof ModuleBroker) {
                    if (++$requests > 100 || ! is_array($message['call'] ?? null)) {
                        throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The module could not complete the request.');
                    }
                    if (($message['call']['method'] ?? null) === 'feed') {
                        abort_if($feedRead || $deadline - hrtime(true) < 6_000_000_000, 429);
                        $feedRead = true;
                    }
                    $this->write($pipes[0], ['data' => $service->answer($message['call'])], $deadline);

                    continue;
                }
                if (isset($message['error'])) {
                    $known = [ExtensionFailure::UNREACHABLE, ExtensionFailure::DENIED, ExtensionFailure::FAILED];
                    throw new ExtensionFailure(in_array($message['error'], $known, true) ? $message['error'] : ExtensionFailure::CRASHED, is_string($message['message'] ?? null) ? $message['message'] : '');
                }
                if (++$requests > self::MAX_REQUESTS) {
                    throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The extension sent more than '.self::MAX_REQUESTS.' requests in one reading.');
                }
                $answer = $this->answer($manifest, $service, is_array($message['request'] ?? null) ? $message['request'] : [], (int) ceil(($deadline - hrtime(true)) / 1_000_000_000));
                if (hrtime(true) > $deadline) {
                    throw new ExtensionFailure(ExtensionFailure::UNREACHABLE, 'The device answered too slowly.');
                }
                $this->write($pipes[0], $answer, $deadline);
            }
        } finally {
            array_map(fclose(...), $pipes);
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
        }
    }

    /**
     * @param  array<mixed>  $request
     * @param  int  $left  seconds until the reading must be over
     * @return array<string, mixed>
     */
    private function answer(ExtensionManifest $manifest, DeviceTransport $device, array $request, int $left): array
    {
        $method = is_string($request['method'] ?? null) ? $request['method'] : '';
        $path = is_string($request['path'] ?? null) ? $request['path'] : '';
        $headers = is_array($request['headers'] ?? null) ? array_filter($request['headers'], is_string(...)) : [];
        $seconds = is_int($request['seconds'] ?? null) ? $request['seconds'] : 20;
        if (! $manifest->allows($method, $path)) {
            return ['refused' => 'The extension asked for a request its manifest does not list: '.mb_substr(mb_scrub("{$method} {$path}"), 0, 200)];
        }
        try {
            $response = $device->send($method, $path, $headers, (string) base64_decode(is_string($request['body'] ?? null) ? $request['body'] : '', true), max(1, min($seconds, self::MAX_REQUEST_SECONDS, $left)));
        } catch (RequestRefused $e) {
            return ['refused' => $e->getMessage()];
        } catch (ConnectionException) {
            return ['unreachable' => 'The device did not answer.'];
        }

        return ['status' => $response['status'], 'headers' => (object) $response['headers'], 'body' => base64_encode($response['body'])];
    }

    /**
     * @param  resource  $pipe
     * @param  array<string, mixed>  $message
     */
    private function write($pipe, array $message, int|float $deadline): void
    {
        $line = json_encode($message, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        while ($line !== '') {
            $read = $except = [];
            $write = [$pipe];
            $left = $deadline - hrtime(true);
            if ($left <= 0 || @stream_select($read, $write, $except, 0, (int) min(200_000, $left / 1000 + 1)) === false) {
                throw self::slow();
            }
            if (! in_array($pipe, $write, true)) {
                continue;
            }
            $sent = @fwrite($pipe, $line);
            if ($sent === false) {
                return; // It ended; reading says why.
            }
            $line = substr($line, $sent);
        }
    }

    /**
     * @param  array<int, resource>  $pipes
     * @return array<mixed>
     */
    private function read(array $pipes, string &$buffer, string &$errors, int|float $deadline, int $limit): array
    {
        while (($end = strpos($buffer, "\n")) === false) {
            $left = $deadline - hrtime(true);
            if ($left <= 0) {
                throw self::slow();
            }
            $read = array_values(array_filter([$pipes[1], $pipes[2]], fn ($pipe): bool => ! feof($pipe)));
            $write = $except = [];
            if ($read !== []) {
                @stream_select($read, $write, $except, 0, (int) min(200_000, $left / 1000 + 1));
            }
            $errors = substr($errors.stream_get_contents($pipes[2], 65536), 0, 4096);
            $buffer .= (string) stream_get_contents($pipes[1], 1048576);
            if (strlen($buffer) > $limit) {
                throw new ExtensionFailure(ExtensionFailure::CRASHED, $limit === self::MAX_LINE
                    ? 'The extension answered with more than 8 MB.' : 'The module gave an invalid answer.');
            }
            if (feof($pipes[1]) && ! str_contains($buffer, "\n")) {
                throw new ExtensionFailure(ExtensionFailure::CRASHED, trim($errors) !== '' ? $errors : 'The extension ended without an answer.');
            }
        }
        if (hrtime(true) >= $deadline) {
            throw self::slow();
        }
        $line = substr($buffer, 0, $end);
        $buffer = substr($buffer, $end + 1);
        try {
            $message = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            // Preserve JSON objects in module responses, including {} and numeric keys.
            if ($limit === self::MAX_ANSWER && is_array($message) && is_array($message['result']['data'] ?? null)) {
                $message['result']['data'] = json_decode($line, false, 64, JSON_THROW_ON_ERROR)->result->data;
            }
        } catch (JsonException) {
            $message = null;
        }

        return is_array($message) ? $message : throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The extension gave an answer the panel cannot read.');
    }

    private static function slow(): ExtensionFailure
    {
        return new ExtensionFailure(ExtensionFailure::CRASHED, 'The extension took too long and was stopped.');
    }

    /** @return list<string> */
    private static function sources(string $directory): array
    {
        if (! is_dir($directory.'/src')) {
            return [];
        }
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory.'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && ! $file->isLink() && $file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }

        return $files;
    }

    private static function php(): string
    {
        // Under php-fpm PHP_BINARY is the server itself.
        return PHP_SAPI === 'cli' ? PHP_BINARY : ((new PhpExecutableFinder)->find(false) ?: throw new RuntimeException('No PHP command line program was found.'));
    }

    /**
     * Every function and built-in class this PHP has without php.ini outside WHOLE (plus
     * filesystem classes in SPL/standard): a new PHP brings nothing in unseen.
     *
     * @return array{functions: string, classes: string}
     */
    private static function restrictions(string $php): array
    {
        $binary = [$php, PHP_VERSION, filemtime($php), filesize($php), self::WHOLE, self::FUNCTIONS, self::DENIED_CLASSES];
        $key = 'extension-restrictions:'.hash('sha256', json_encode($binary, JSON_THROW_ON_ERROR));

        return Cache::remember($key, 86400, fn (): array => self::inspectPhp($php));
    }

    /** @return array{functions: string, classes: string} */
    private static function inspectPhp(string $php): array
    {
        $code = '$f=[]; foreach (get_loaded_extensions() as $e) if (!in_array($e, $argv, true)) foreach (get_extension_funcs($e) ?: [] as $fn) $f[]=$fn;'
            .' $c=[]; foreach (get_declared_classes() as $cl) { $e=(new ReflectionClass($cl))->getExtensionName(); if ($e !== false && !in_array($e, $argv, true)) $c[]=$cl; }'
            .' echo json_encode(["functions"=>$f,"classes"=>$c]);';
        $process = proc_open([$php, '-n', '-r', $code, '--', ...self::WHOLE], [1 => ['pipe', 'w']], $pipes, null, []);
        $raw = is_resource($process) ? (string) stream_get_contents($pipes[1]) : '';
        $decoded = json_decode($raw, true);
        if (! is_resource($process) || proc_close($process) !== 0 || ! is_array($decoded)
            || ! is_array($decoded['functions'] ?? null) || ! is_array($decoded['classes'] ?? null)
            || ! in_array('proc_open', $decoded['functions'], true)) {
            throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The panel could not prepare the restricted process.');
        }

        return [
            'functions' => implode(',', array_diff($decoded['functions'], explode(' ', self::FUNCTIONS))),
            'classes' => implode(',', array_values(array_unique([...$decoded['classes'], ...self::DENIED_CLASSES]))),
        ];
    }
}
