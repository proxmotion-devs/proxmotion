# Proxmotion: the SSH keys the panel manages on the server (docs/adr/0010 and
# 0049 in the Proxmotion repository). Installed and run by Proxmotion through
# the QEMU guest agent; changes to this file are overwritten.
#
# C:\ProgramData\Proxmotion\ssh-keys.json (written by Proxmotion):
#   { "username": "Administrator",
#     "ssh_keys": ["ssh-ed25519 AAAA... user@host"],
#     "removed_ssh_keys": ["ssh-ed25519 AAAA... old@host"] }
#
# OpenSSH Server reads the keys of administrators from
# C:\ProgramData\ssh\administrators_authorized_keys, and only while SYSTEM and
# Administrators alone may access it. Removes every line of that file that
# contains the key of a removed_ssh_keys line, appends each key of ssh_keys
# that is not there yet, and takes removed keys out of the user's own
# .ssh\authorized_keys too (Cloudbase-Init puts the keys of a new server
# there). Lines Proxmotion does not know stay. Safe to run any number of times.
$ErrorActionPreference = 'Stop'

$dir = 'C:\ProgramData\Proxmotion'
$config = Get-Content -Raw -Path (Join-Path $dir 'ssh-keys.json') | ConvertFrom-Json
$user = [string]$config.username

# Dots alone (., ..) would name another folder of C:\Users, or C:\Users itself.
if ($user -notmatch '^[A-Za-z0-9._-]+$' -or $user -match '^\.+$') {
    [Console]::Error.WriteLine("Invalid user name: $user")
    exit 2
}

# A key is told by its base64 blob, the field after its type; options may
# come before the type, so every field of a line is compared. Blobs are
# case-sensitive, so no PowerShell hashtables.
$wanted = New-Object 'System.Collections.Generic.Dictionary[string,string]'
$order = New-Object 'System.Collections.Generic.List[string]'
$removed = New-Object 'System.Collections.Generic.HashSet[string]'

foreach ($line in @($config.ssh_keys)) {
    $fields = ([string]$line).Trim() -split '\s+'
    if ($fields.Count -ge 2 -and -not $wanted.ContainsKey($fields[1])) {
        $wanted[$fields[1]] = ([string]$line).Trim()
        $order.Add($fields[1])
    }
}

foreach ($line in @($config.removed_ssh_keys)) {
    $fields = ([string]$line).Trim() -split '\s+'
    if ($fields.Count -ge 2 -and -not $wanted.ContainsKey($fields[1])) {
        [void]$removed.Add($fields[1])
    }
}

# The lines of a file without the removed keys; $present collects the wanted
# keys found on the kept lines.
function Get-KeptLines([string] $path, $present) {
    $kept = New-Object 'System.Collections.Generic.List[string]'

    if (-not (Test-Path -LiteralPath $path)) {
        return , $kept
    }

    foreach ($line in [System.IO.File]::ReadAllLines($path)) {
        $fields = $line.Trim() -split '\s+'

        if (@($fields | Where-Object { $removed.Contains($_) }).Count -gt 0) {
            continue
        }

        foreach ($field in $fields) {
            if ($wanted.ContainsKey($field)) {
                [void]$present.Add($field)
            }
        }

        $kept.Add($line)
    }

    return , $kept
}

# UTF-8 without a byte order mark, which sshd would read as part of a key.
function Write-Lines([string] $path, $lines) {
    $text = if ($lines.Count -gt 0) { ($lines -join "`r`n") + "`r`n" } else { '' }
    [System.IO.File]::WriteAllText($path, $text, (New-Object System.Text.UTF8Encoding($false)))
}

$sshDir = Join-Path $env:ProgramData 'ssh'
$adminFile = Join-Path $sshDir 'administrators_authorized_keys'

function Test-Link([string] $path) {
    $item = Get-Item -LiteralPath $path -Force -ErrorAction SilentlyContinue

    return ($null -ne $item) -and (($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0)
}

# Any user may create folders in C:\ProgramData. This script runs as SYSTEM, so
# it never writes through a link a user made there, and the folder is owned by
# SYSTEM before anything is written: its owner may always change its ACL.
if (Test-Link $sshDir) {
    [Console]::Error.WriteLine("$sshDir is a link (junction or symbolic link): refusing to write through it.")
    exit 1
}

New-Item -ItemType Directory -Force -Path $sshDir | Out-Null

# SYSTEM and Administrators may change it; other users may read it, as OpenSSH's
# own installer leaves it (ssh.exe reads ssh_config there). /reset (the folder
# only: the host keys keep their own ACLs) drops explicit entries a user who made
# the folder may have added, which /grant:r would keep (verified 2026-12-11).
foreach ($arguments in @(
        @('/setowner', '*S-1-5-18', '/L', '/Q'),
        @('/reset', '/L', '/Q'),
        @('/inheritance:r', '/grant:r', '*S-1-5-18:(OI)(CI)F', '*S-1-5-32-544:(OI)(CI)F', '*S-1-5-11:(OI)(CI)RX', '/L', '/Q')
    )) {
    # /L: a link a user raced in place of the folder gets the ACL itself, never
    # what it points to.
    & icacls.exe $sshDir @arguments | Out-Null

    if ($LASTEXITCODE -ne 0) {
        [Console]::Error.WriteLine("icacls $($arguments[0]) of $sshDir failed with exit code $LASTEXITCODE.")
        exit 1
    }
}

# Once the folder is locked no user can swap it for a link any more; one swapped
# in before that is refused.
if (Test-Link $sshDir) {
    [Console]::Error.WriteLine("$sshDir was replaced by a link while it was being locked: refusing to write through it.")
    exit 1
}

# A link in place of the file is removed (not what it points to); the file is
# written anew. Remove-Item would ask before removing a directory link, which
# fails without a console; Directory.Delete without recursion removes only the
# link.
if (Test-Link $adminFile) {
    if ((Get-Item -LiteralPath $adminFile -Force).PSIsContainer) {
        [System.IO.Directory]::Delete($adminFile)
    } else {
        [System.IO.File]::Delete($adminFile)
    }
}

# Administrators (S-1-5-32-544) and SYSTEM (S-1-5-18) only, by SID so that
# localized group names do not matter. The owner becomes SYSTEM (an owner may
# always change the ACL) and /reset drops explicit entries (e.g. Users) that
# /inheritance:r would keep and sshd would refuse. A file that exists is locked
# before it is read, so no user can change it while it is rewritten.
function Lock-AdminFile {
    foreach ($arguments in @(
            @('/setowner', '*S-1-5-18', '/Q'),
            @('/reset', '/Q'),
            @('/inheritance:r', '/grant:r', '*S-1-5-32-544:F', '/grant:r', '*S-1-5-18:F', '/Q')
        )) {
        & icacls.exe $adminFile @arguments | Out-Null

        if ($LASTEXITCODE -ne 0) {
            [Console]::Error.WriteLine("icacls $($arguments[0]) of $adminFile failed with exit code $LASTEXITCODE.")
            exit 1
        }
    }
}

if (Test-Path -LiteralPath $adminFile) {
    Lock-AdminFile
}

$present = New-Object 'System.Collections.Generic.HashSet[string]'
$lines = Get-KeptLines $adminFile $present

foreach ($blob in $order) {
    if (-not $present.Contains($blob)) {
        $lines.Add($wanted[$blob])
    }
}

Write-Lines $adminFile $lines
Lock-AdminFile

$userHome = Join-Path "$env:SystemDrive\" "Users\$user"
$userSsh = Join-Path $userHome '.ssh'
$userFile = Join-Path $userSsh 'authorized_keys'

# Whether the user is a member of the local Administrators group (S-1-5-32-544),
# who may write anywhere anyway. False when it cannot be told.
function Test-LocalAdministrator([string] $name) {
    try {
        $sid = (New-Object System.Security.Principal.NTAccount($env:COMPUTERNAME, $name)).Translate([System.Security.Principal.SecurityIdentifier]).Value

        foreach ($member in @(Get-LocalGroupMember -SID 'S-1-5-32-544' -ErrorAction Stop)) {
            if ($member.SID.Value -eq $sid) {
                return $true
            }
        }
    } catch {
    }

    return $false
}

# The user owns their profile and could swap a folder in it for a link
# (junction or symbolic link) between any check and the write, which runs as
# SYSTEM. A user who is no administrator could reach files only SYSTEM may
# write that way, so their own file is left alone (sshd reads the keys of
# administrators from administrators_authorized_keys anyway). Links are still
# refused for administrators.
$cleanUserFile = $removed.Count -gt 0

if ($cleanUserFile -and -not (Test-LocalAdministrator $user)) {
    [Console]::Error.WriteLine("$user is not a member of the local Administrators group: removed keys are not taken out of $userFile.")
    $cleanUserFile = $false
}

if ($cleanUserFile) {
    foreach ($path in @($userHome, $userSsh, $userFile)) {
        if (Test-Link $path) {
            [Console]::Error.WriteLine("$path is a link (junction or symbolic link): refusing to write through it.")
            exit 2
        }
    }
}

if ($cleanUserFile -and (Test-Path -LiteralPath $userFile)) {
    $ignored = New-Object 'System.Collections.Generic.HashSet[string]'
    Write-Lines $userFile (Get-KeptLines $userFile $ignored)
}
