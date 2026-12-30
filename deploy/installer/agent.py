#!/usr/bin/python3
"""Host boundary, protocol 1. No application-controlled executable paths.

Runs as a root service on a native install, and with --compose as the updater
container of a Docker Compose install (docs/adr/0072)."""
import collections
import json
import os
import pathlib
import pwd
import re
import shutil
import signal
import socket
import struct
import subprocess
import sys
import time
import uuid

STATE = pathlib.Path('/var/lib/proxmotion-agent')
SOCKET = '/run/proxmotion-agent/agent.sock'
COMMAND = '/usr/local/bin/proxmotion'
VERSION = re.compile(r'(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-(?:beta|rc)\.(0|[1-9][0-9]*))?')
SECRET = re.compile(r'password|passwd|secret|token|authorization|cookie|private.key|://|APP_KEY|[A-Za-z0-9+/=_-]{48,}', re.I)
UNITS = ('proxmotion-worker', 'proxmotion-scheduler', 'proxmotion-reverb',
         'proxmotion-console-proxy', 'nginx', 'php8.4-fpm', 'mariadb', 'redis-server')


def sanitized(lines, count):
    return [re.sub(r'[\x00-\x1f\x7f]', '', line)[:512]
            for line in lines if not SECRET.search(line)][-count:]


def identifier(value):
    if not isinstance(value, str) or len(value) != 36 or str(uuid.UUID(value)) != value:
        raise ValueError('Invalid uuid')
    return value


def validate(request):
    fields = {'protocol', 'request', 'expires', 'action', 'parameters'}
    if not isinstance(request, dict) or set(request) != fields:
        raise ValueError('Unknown or missing fields')
    if type(request['protocol']) is not int or request['protocol'] != 1:
        raise ValueError('Unsupported protocol')
    identifier(request['request'])
    if type(request['expires']) is not int or not time.time() <= request['expires'] <= time.time() + 300:
        raise ValueError('Expired request')
    action, params = request['action'], request['parameters']
    allowed = {'health.read': set(), 'upgrade.plan': {'version'},
               'upgrade.start': {'version', 'plan'}, 'operation.status': {'operation'}}
    if not isinstance(action, str) or action not in allowed or not isinstance(params, dict) or set(params) != allowed[action]:
        raise ValueError('Unknown action or parameters')
    if action.startswith('upgrade.'):
        if not isinstance(params['version'], str) or len(params['version']) > 80 or not VERSION.fullmatch(params['version']):
            raise ValueError('Invalid release version')
    for key in ('plan', 'operation'):
        if key in params:
            identifier(params[key])


def peer_allowed(connection, account='proxmotion'):
    _, uid, _ = struct.unpack('3i', connection.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
    return uid == pwd.getpwnam(account).pw_uid


def run(arguments, timeout=15):
    return subprocess.run(arguments, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                          stderr=subprocess.DEVNULL, timeout=timeout, check=True).stdout.decode('utf-8', 'replace')


class Agent:
    # The account of the panel's processes, the only callers.
    account = 'proxmotion'

    def __init__(self, state=STATE):
        self.state = state
        self.requests = collections.deque()
        self.health = None
        self.signatures = {}
        state.mkdir(mode=0o700, parents=True, exist_ok=True)

    def read(self, name):
        return json.loads((self.state / (name + '.json')).read_text())

    def save(self, name, data):
        temporary = self.state / (name + '.tmp')
        with temporary.open('w') as stream:
            json.dump(data, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, self.state / (name + '.json'))

    def signed(self, version):
        # The root-owned installer downloads from its fixed release source and
        # verifies the SSH signature before extraction or installer handover.
        try:
            run(self.verify_command(version), 90)
            return True
        except (OSError, subprocess.SubprocessError):
            return False

    def verify_command(self, version):
        return [COMMAND, 'upgrade', '--verify-release', '--version', version]

    def upgrade_command(self, version):
        return [COMMAND, 'upgrade', '--version', version]

    def preflight(self, version):
        run(['/usr/sbin/runuser', '-u', 'proxmotion', '--', '/usr/bin/php8.4',
             '/opt/proxmotion/current/panel/artisan', 'agent:preflight', version], 60)

    def spawn(self, operation):
        # A unit of its own, outside this service's sandbox and cgroup: the
        # upgrade restarts this service, and a restart must not end it or
        # remove the private /tmp it works in.
        run(['/usr/bin/systemd-run', '--unit', 'proxmotion-upgrade-' + operation, '--collect',
             '--quiet', '--property=Type=exec', '--setenv=PATH=/usr/sbin:/usr/bin:/sbin:/bin',
             '/usr/bin/python3', '-I', '-B', '/usr/local/lib/proxmotion-agent/agent.py',
             '--run', operation], 30)

    # What the operation's log says once nothing runs it any more.
    gone = 'The upgrade ended without a result, for example because the server restarted. Run the upgrade again.'

    def alive(self, operation):
        # An ended unit is collected, and systemd calls a unit it does not know inactive.
        state = run(['/usr/bin/systemctl', 'show', 'proxmotion-upgrade-' + operation, '--property=ActiveState', '--value'])
        return state.strip() not in ('inactive', 'failed')

    def reconcile(self, operation):
        entry = self.read('operation-' + operation)
        if entry['phase'] in ('queued', 'running') and not self.alive(operation):
            # It may have ended between the two looks.
            entry = self.read('operation-' + operation)
            if entry['phase'] in ('queued', 'running'):
                entry.update(phase='failed', exit_status=1, finished_at=int(time.time()),
                             logs=entry['logs'] + [self.gone])
                self.save('operation-' + operation, entry)
        return entry

    def checked(self, version, now):
        # The Updates page asks on every visit; a release's signature does not change.
        cached = self.signatures.get(version)
        if cached is None or cached[1] < now - 600:
            cached = (self.signed(version), now)
            self.signatures[version] = cached
        return cached[0]

    def handle(self, request):
        validate(request)
        request_id = request['request']
        replay = self.state / ('request-' + request_id + '.json')
        if replay.exists():
            saved = self.read('request-' + request_id)
            if saved['action'] != request['action'] or saved['parameters'] != request['parameters']:
                raise ValueError('Request uuid reused')
            return saved['response']
        now = time.time()
        while self.requests and self.requests[0] < now - 60:
            self.requests.popleft()
        if len(self.requests) >= 60:
            raise ValueError('Rate limit exceeded')
        self.requests.append(now)
        action, params = request['action'], request['parameters']
        if action == 'health.read':
            response = self.collect_health()
        elif action == 'upgrade.plan':
            plan = str(uuid.uuid4())
            response = {'plan': plan, 'version': params['version'],
                        'status': 'signed' if self.checked(params['version'], now) else 'unsigned',
                        'expires': int(now) + 300}
            self.save('plan-' + plan, response)
        elif action == 'upgrade.start':
            plan = self.read('plan-' + params['plan'])
            if plan['version'] != params['version'] or plan['status'] != 'signed' or plan['expires'] < now:
                raise ValueError('Invalid plan')
            # A plan can start only once, even with a different request uuid.
            operation = self.state / ('operation-' + params['plan'] + '.json')
            if not operation.exists():
                for file in self.state.glob('operation-*.json'):
                    if self.reconcile(file.stem[len('operation-'):])['phase'] in ('queued', 'running'):
                        raise ValueError('Another operation needs reconciliation')
                if not self.signed(params['version']):
                    raise ValueError('Release is not signed')
                self.save('operation-' + params['plan'], {'operation': params['plan'],
                          'target': params['version'], 'phase': 'queued', 'started_at': int(now),
                          'finished_at': None, 'exit_status': None, 'logs': []})
                try:
                    self.spawn(params['plan'])
                except (OSError, subprocess.SubprocessError):
                    # Nothing started: a queued operation would block every later upgrade.
                    failed = self.read('operation-' + params['plan'])
                    failed.update(phase='failed', exit_status=1, finished_at=int(time.time()))
                    self.save('operation-' + params['plan'], failed)
                    raise
            response = {'operation': params['plan']}
        else:
            response = self.reconcile(params['operation'])
        # Bound disk use; old request identities are retained until expiry.
        for pattern, age in (('request-*.json', 600), ('plan-*.json', 86400)):
            for file in self.state.glob(pattern):
                if file.stat().st_mtime < now - age:
                    file.unlink()
        self.save('request-' + request_id, {'action': action, 'parameters': params, 'response': response})
        return response

    def collect_health(self):
        if not self.health or self.health['observed_at'] <= time.time() - 30:
            self.health = self.observe()
        return self.health

    def observe(self):
        services = {}
        for unit in UNITS:
            try:
                values = run(['/usr/bin/systemctl', 'show', unit, '--property=ActiveState,Result,NRestarts']).splitlines()
                logs = run(['/usr/bin/journalctl', '-u', unit, '-n', '50', '--no-pager', '-o', 'cat'])
                services[unit] = {**dict(line.split('=', 1) for line in values if '=' in line),
                                  'logs': sanitized(logs.splitlines(), 50)}
            except (OSError, subprocess.SubprocessError):
                services[unit] = {'ActiveState': 'unknown', 'logs': []}
        sizes = {}
        for path in ('/opt/proxmotion/shared/storage', '/var/lib/mysql'):
            try:
                sizes[path] = int(run(['/usr/bin/du', '-sx', '--block-size=1', path], 5).split()[0])
            except (OSError, ValueError, subprocess.SubprocessError):
                sizes[path] = None
        return self.observation(services, sizes, '/opt/proxmotion')

    def observation(self, services, sizes, path):
        disk = shutil.disk_usage(path)
        return {'observed_at': int(time.time()), 'services': services, 'sizes': sizes,
                'cpu_load': list(os.getloadavg()), 'memory': pathlib.Path('/proc/meminfo').read_text().splitlines()[:3],
                'disk': {'total': disk.total, 'free': disk.free}}

    def surroundings(self):
        return {'env': {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin'}}

    def execute(self, operation):
        entry = self.read('operation-' + operation)
        if entry['phase'] != 'queued':
            return  # Never repeat an uncertain migration after restart.
        entry['phase'] = 'running'
        self.save('operation-' + operation, entry)
        try:
            self.preflight(entry['target'])
            process = subprocess.Popen(self.upgrade_command(entry['target']),
                                       stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                                       **self.surroundings())
            # Bounded reads also handle a malicious/accidental line without newline.
            while True:
                line = process.stdout.readline(4096)
                if not line:
                    break
                if len(line) == 4096 and not line.endswith(b'\n'):
                    while line and not line.endswith(b'\n'):
                        line = process.stdout.readline(4096)
                    continue
                entry['logs'] = sanitized(entry['logs'] + [line.decode('utf-8', 'replace').rstrip()], 200)
                self.save('operation-' + operation, entry)
            entry['exit_status'] = process.wait()
        except (OSError, subprocess.SubprocessError):
            entry['exit_status'] = 1
        entry['phase'] = 'succeeded' if entry['exit_status'] == 0 else 'failed'
        entry['finished_at'] = int(time.time())
        self.save('operation-' + operation, entry)


class ComposeAgent(Agent):
    """The updater container: the Docker socket and the project directory, nothing else of the host."""
    account = 'www-data'
    project_directory = '/project'
    docker = '/usr/local/bin/docker'
    # The names System health and the error center know from native installs.
    units = {'worker': 'proxmotion-worker', 'scheduler': 'proxmotion-scheduler', 'reverb': 'proxmotion-reverb',
             'console-proxy': 'proxmotion-console-proxy', 'redis': 'redis-server'}

    def verify_command(self, version):
        return [COMMAND, 'upgrade', '--compose', '--verify-release', '--version', version]

    def upgrade_command(self, version):
        return [COMMAND, 'upgrade', '--compose', '--verify-images', '--version', version]

    def itself(self):
        # A container's host name is its id. Compose must be told the project and where its
        # directory is on the host, or it would recreate this service with a directory of its own.
        labels, mounts, image = run([self.docker, 'inspect', '--format',
                                     '{{json .Config.Labels}}\n{{json .Mounts}}\n{{.Image}}', socket.gethostname()]).splitlines()
        source = [mount['Source'] for mount in json.loads(mounts) if mount['Destination'] == self.project_directory]
        return {'COMPOSE_PROJECT_NAME': json.loads(labels)['com.docker.compose.project'],
                'PROXMOTION_PROJECT_DIR': source[0]}, image

    def surroundings(self):
        names = ('PATH', 'HOME', 'COMPOSE_PROJECT_NAME', 'PROXMOTION_PROJECT_DIR')
        return {'cwd': self.project_directory, 'env': {name: os.environ[name] for name in names if name in os.environ}}

    def preflight(self, version):
        subprocess.run([self.docker, 'compose', '--env-file', '.env', 'exec', '-T', 'worker', 'php', 'artisan',
                        'agent:preflight', version], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                       stderr=subprocess.DEVNULL, timeout=120, check=True, **self.surroundings())

    def spawn(self, operation):
        # A container of its own: the upgrade recreates this one, too.
        environment, image = self.itself()
        run([self.docker, 'run', '--detach', '--rm', '--name', 'proxmotion-upgrade-' + operation,
             '--volumes-from', socket.gethostname(), '--security-opt', 'no-new-privileges:true', '--cap-drop', 'ALL',
             '--cap-add', 'CHOWN', '--cap-add', 'DAC_OVERRIDE', '--cap-add', 'FOWNER',
             *(argument for name, value in environment.items() for argument in ('--env', name + '=' + value)),
             image, '--run', operation], 60)

    gone = 'The container that ran the upgrade is gone. Run the upgrade again.'

    def alive(self, operation):
        return bool(run([self.docker, 'ps', '--quiet', '--filter',
                         'name=^/?proxmotion-upgrade-' + operation + '$']).strip())

    def observe(self):
        environment, _ = self.itself()
        ids = run([self.docker, 'ps', '--all', '--quiet', '--filter',
                   'label=com.docker.compose.project=' + environment['COMPOSE_PROJECT_NAME']]).split()
        rows = run([self.docker, 'inspect', '--format', '{{index .Config.Labels "com.docker.compose.service"}} '
                    '{{index .Config.Labels "com.docker.compose.oneoff"}} {{.State.Status}} {{.RestartCount}} '
                    '{{.State.ExitCode}} {{if .State.Health}}{{.State.Health.Status}}{{end}}', *ids]).splitlines()
        services = {}
        for row in rows:
            service, oneoff, status, restarts, exit_code, *health = row.split()
            if oneoff == 'True' or (service == 'migrate' and (status != 'exited' or exit_code == '0')):
                continue
            state = 'active' if status == 'running' and health != ['unhealthy'] else (health or [status])[0]
            unit = self.units.get(service, service)
            if unit not in services or state != 'active':
                services[unit] = {'ActiveState': state, 'NRestarts': restarts, 'logs': []}
        # For the support period on the panel's Updates page; never worth failing over.
        try:
            engine = run([self.docker, 'version', '--format', '{{.Server.Version}}']).strip()
        except (OSError, subprocess.SubprocessError):
            engine = ''
        return {**self.observation(services, {}, self.project_directory), 'docker': engine}


def serve(agent):
    os.umask(0o077)
    if os.path.exists(SOCKET):
        os.unlink(SOCKET)
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as server:
        server.bind(SOCKET)
        os.chown(SOCKET, 0, pwd.getpwnam(agent.account).pw_gid)
        os.chmod(SOCKET, 0o660)
        server.listen(8)
        # A stopped updater leaves no socket behind: the panel shows the command again.
        # As a container's first process it would otherwise ignore the signal, too.
        signal.signal(signal.SIGTERM, lambda *_: (os.unlink(SOCKET), os._exit(0)))
        while True:
            connection, _ = server.accept()
            with connection:
                connection.settimeout(3)
                try:
                    if not peer_allowed(connection, agent.account):
                        raise ValueError('Peer refused')
                    raw = bytearray()
                    while b'\n' not in raw and len(raw) <= 8192:
                        chunk = connection.recv(min(1024, 8193 - len(raw)))
                        if not chunk:
                            break
                        raw.extend(chunk)
                    if len(raw) > 8192 or not raw.endswith(b'\n'):
                        raise ValueError('Invalid request size')
                    response = {'protocol': 1, 'ok': True, 'result': agent.handle(json.loads(raw))}
                except Exception:  # noqa: BLE001 - one bad request must never stop the agent
                    response = {'protocol': 1, 'ok': False, 'error': 'Request refused or observation unavailable'}
                try:
                    connection.sendall(json.dumps(response).encode() + b'\n')
                except OSError:
                    pass


if __name__ == '__main__':
    arguments = sys.argv[1:]
    kind = Agent
    if arguments[:1] == ['--compose']:
        kind, arguments = ComposeAgent, arguments[1:]
    if len(arguments) == 2 and arguments[0] == '--run':
        kind().execute(identifier(arguments[1]))
    else:
        serve(kind())
