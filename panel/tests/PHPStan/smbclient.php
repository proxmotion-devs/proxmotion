<?php

declare(strict_types=1);

/*
 * The functions of the PHP extension smbclient (docs/adr/0084) for PHPStan, which
 * also runs where the extension is not installed. Never loaded by the panel.
 */

const SMBCLIENT_OPT_TIMEOUT = 17;
const SMBCLIENT_OPT_AUTO_ANONYMOUS_LOGIN = 10;
const SMBCLIENT_OPT_ENCRYPT_LEVEL = 4;
const SMBCLIENT_ENCRYPTLEVEL_REQUIRE = 2;

/** @return resource */
function smbclient_state_new() {}

/** @param  resource  $state */
function smbclient_state_init($state, ?string $workgroup = null, ?string $username = null, ?string $password = null): bool {}

/** @param  resource  $state */
function smbclient_state_errno($state): int {}

/** @param  resource  $state */
function smbclient_option_set($state, int $option, mixed $value): bool {}

/**
 * @param  resource  $state
 * @return array<string, int>|false
 */
function smbclient_stat($state, string $uri): array|false {}

/**
 * @param  resource  $state
 * @return resource|false
 */
function smbclient_open($state, string $uri, string $mode, int $mask = 0666) {}

/**
 * @param  resource  $state
 * @return resource|false
 */
function smbclient_creat($state, string $uri, int $mask = 0666) {}

/**
 * @param  resource  $state
 * @param  resource  $file
 */
function smbclient_lseek($state, $file, int $offset, int $whence): int|false {}

/**
 * @param  resource  $state
 * @param  resource  $file
 */
function smbclient_read($state, $file, int $count): string|false {}

/**
 * @param  resource  $state
 * @param  resource  $file
 */
function smbclient_write($state, $file, string $buffer, int $count = 0): int|false {}

/**
 * @param  resource  $state
 * @param  resource  $file
 */
function smbclient_close($state, $file): bool {}

/** @param  resource  $state */
function smbclient_unlink($state, string $uri): bool {}
