"""Linux process boundary for PHP extensions. Invoked only by the trusted panel."""

import ctypes as C
import errno
import fcntl
import os
import platform
import re
import subprocess
import struct
import sys

LIBC = C.CDLL(None, use_errno=True)

# Linux x86-64 and arm64 share the Landlock syscall numbers.
CREATE_RULESET, ADD_RULE, RESTRICT_SELF = 444, 445, 446
EXECUTE = 1 << 0
READ_FILE = 1 << 2
READ_DIR = 1 << 3


class Ruleset(C.Structure):
    _fields_ = [("handled_access_fs", C.c_uint64)]


class ArgCompare(C.Structure):
    _fields_ = [
        ("arg", C.c_uint),
        ("op", C.c_uint),
        ("datum_a", C.c_uint64),
        ("datum_b", C.c_uint64),
    ]


def checked(result):
    if result < 0:
        raise OSError(C.get_errno(), "sandbox setup failed")
    return result


def linked_libraries(php):
    # Resolve only the dependencies of the trusted PHP binary. Allowing
    # entire library directories could expose unrelated application files.
    result = subprocess.run(
        ["/usr/bin/ldd", php], env={"LC_ALL": "C"}, capture_output=True,
        check=True, text=True, timeout=5,
    )
    libraries = []
    for line in result.stdout.splitlines():
        match = re.search(r"(?:=>\s+|^\s*)(/[^\s]+)\s+\(", line)
        if match:
            path = os.path.realpath(match.group(1))
            if not os.path.isfile(path):
                raise RuntimeError("PHP library missing")
            libraries.append(path)
        elif "not found" in line:
            raise RuntimeError("PHP library missing")
    if not libraries:
        raise RuntimeError("PHP libraries unavailable")
    return libraries


def filesystem(source, php, libraries):
    abi = checked(LIBC.syscall(CREATE_RULESET, 0, 0, 1))
    if abi < 3:
        raise RuntimeError("Landlock ABI 3 required")
    # ABI 3 handles all filesystem rights through TRUNCATE. New ABI rights
    # are included where available, including device ioctl (ABI 5).
    handled = (1 << 15) - 1
    if abi >= 5:
        handled |= 1 << 15
    rules = Ruleset(handled)
    fd = checked(LIBC.syscall(CREATE_RULESET, C.byref(rules), C.sizeof(rules), 0))

    def allow(path, rights):
        parent = os.open(path, os.O_PATH | os.O_CLOEXEC)
        try:
            # Kernel landlock_path_beneath_attr is packed: native-endian u64 + s32.
            rule = C.create_string_buffer(struct.pack("=Qi", rights, parent))
            checked(LIBC.syscall(ADD_RULE, fd, 1, C.byref(rule), 0))
        finally:
            os.close(parent)

    try:
        allow(source, READ_FILE | READ_DIR)
        allow(php, READ_FILE | EXECUTE)
        for loader in ('/lib64/ld-linux-x86-64.so.2', '/lib/ld-linux-aarch64.so.1'):
            if os.path.isfile(loader):
                allow(loader, READ_FILE | EXECUTE)
        # Only the exact linked library files are readable.
        for path in libraries:
            allow(path, READ_FILE)
        for path in ("/etc/ld.so.cache", "/dev/urandom", "/dev/null"):
            if os.path.exists(path):
                allow(path, READ_FILE)
        checked(LIBC.syscall(RESTRICT_SELF, fd, 0))
    finally:
        os.close(fd)


def syscalls(sec):
    sec.seccomp_init.argtypes = [C.c_uint32]
    sec.seccomp_init.restype = C.c_void_p
    sec.seccomp_syscall_resolve_name.argtypes = [C.c_char_p]
    sec.seccomp_syscall_resolve_name.restype = C.c_int
    sec.seccomp_rule_add_array.argtypes = [
        C.c_void_p, C.c_uint32, C.c_int, C.c_uint, C.POINTER(ArgCompare)
    ]
    sec.seccomp_load.argtypes = [C.c_void_p]
    sec.seccomp_release.argtypes = [C.c_void_p]
    allow = 0x7FFF0000
    deny = 0x00050000 | errno.EPERM
    context = sec.seccomp_init(deny)
    if not context:
        raise RuntimeError("seccomp setup failed")

    # Only the ordinary interpreter, loader, allocator and pipe I/O calls.
    # In particular, socket creation, process creation, process signalling,
    # namespaces, ptrace and io_uring are absent. Landlock checks file opens.
    names = """
        read write readv writev pread64 close close_range lseek
        open openat stat lstat fstat newfstatat statx access faccessat faccessat2
        readlink readlinkat getdents getdents64 getcwd chdir
        brk mmap mmap2 mprotect munmap mremap madvise
        rt_sigaction rt_sigprocmask rt_sigreturn sigaltstack
        arch_prctl set_tid_address set_robust_list rseq futex futex_time64
        getrandom gettimeofday clock_gettime clock_getres time
        nanosleep clock_nanosleep poll ppoll select pselect6
        getpid getppid gettid getuid geteuid getgid getegid
        getgroups uname sysinfo sched_getaffinity getrlimit
        execve exit exit_group
    """.split()
    try:
        for name in names:
            number = sec.seccomp_syscall_resolve_name(name.encode("ascii"))
            if number >= 0 and sec.seccomp_rule_add_array(context, allow, number, 0, None) < 0:
                raise RuntimeError("seccomp rule failed")
        for name in (b"fcntl", b"fcntl64"):
            number = sec.seccomp_syscall_resolve_name(name)
            if number >= 0:
                for command in (fcntl.F_GETFD, fcntl.F_SETFD, fcntl.F_GETFL, fcntl.F_SETFL):
                    comparison = ArgCompare(1, 4, command, 0)
                    if sec.seccomp_rule_add_array(context, allow, number, 1, C.byref(comparison)) < 0:
                        raise RuntimeError("seccomp descriptor rule failed")
        number = sec.seccomp_syscall_resolve_name(b"prlimit64")
        # Read our own limits only (pid == 0 and new_limit == NULL).
        comparisons = (ArgCompare * 2)(ArgCompare(0, 4, 0, 0), ArgCompare(2, 4, 0, 0))
        if number < 0 or sec.seccomp_rule_add_array(context, allow, number, 2, comparisons) < 0:
            raise RuntimeError("seccomp limit rule failed")
        if sec.seccomp_load(context) < 0:
            raise RuntimeError("seccomp load failed")
    finally:
        sec.seccomp_release(context)


def main():
    if sys.platform != "linux" or platform.machine() not in ("x86_64", "aarch64"):
        raise RuntimeError("unsupported sandbox platform")
    source = os.path.realpath(sys.argv[1])
    php = os.path.realpath(sys.argv[2])
    if not os.path.isdir(source) or not os.path.isfile(php):
        raise RuntimeError("invalid sandbox paths")
    libraries = linked_libraries(php)
    sec = C.CDLL("libseccomp.so.2")
    # No descriptor inherited from the panel may bypass path restrictions.
    for fd in os.listdir("/proc/self/fd"):
        number = int(fd)
        if number > 2:
            try:
                os.close(number)
            except OSError as error:
                if error.errno != errno.EBADF:
                    raise
    checked(LIBC.prctl(38, 1, 0, 0, 0))  # PR_SET_NO_NEW_PRIVS
    filesystem(source, php, libraries)
    syscalls(sec)
    os.execve(php, [php, *sys.argv[3:]], {})


if __name__ == "__main__":
    try:
        main()
    except (OSError, RuntimeError, ValueError, IndexError, subprocess.SubprocessError):
        # No diagnostic with source paths or environment goes to the handler.
        sys.stderr.write("Extension process isolation unavailable.\n")
        sys.exit(126)
