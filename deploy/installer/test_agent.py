import json
import pathlib
import socket
import struct
import tempfile
import time
import unittest
import uuid
from unittest.mock import Mock, patch

import agent


def request(action='health.read', **parameters):
    return {'protocol': 1, 'request': str(uuid.uuid4()), 'expires': int(time.time()) + 60,
            'action': action, 'parameters': parameters}


class AgentTests(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.agent = agent.Agent(pathlib.Path(self.directory.name))

    def test_validation(self):
        agent.validate(request())
        for field, value in [('protocol', True), ('expires', 0), ('request', '../bad'),
                             ('action', 'shell.exec'), ('parameters', {'path': '/tmp'})]:
            with self.subTest(field=field), self.assertRaises(ValueError):
                data = request()
                data[field] = value
                agent.validate(data)
        data = request()
        data['extra'] = True
        with self.assertRaises(ValueError):
            agent.validate(data)

    def test_versions(self):
        for version in ('1.0.8-beta.2', '1.0.8-rc.1', '1.0.8'):
            agent.validate(request('upgrade.plan', version=version))
        for version in ('01.2.3', '1.0.8;id', '--help', '../1.2.3', '1.2.3-beta.01', 'v1.2.3', '1.2.3\n'):
            with self.subTest(version=version), self.assertRaises(ValueError):
                agent.validate(request('upgrade.plan', version=version))

    def test_peer(self):
        connection = Mock()
        connection.getsockopt.return_value = struct.pack('3i', 5, 123, 456)
        with patch('agent.pwd.getpwnam', return_value=Mock(pw_uid=123)):
            self.assertTrue(agent.peer_allowed(connection))
        with patch('agent.pwd.getpwnam', return_value=Mock(pw_uid=124)):
            self.assertFalse(agent.peer_allowed(connection))
        connection.getsockopt.assert_called_with(socket.SOL_SOCKET, socket.SO_PEERCRED, 12)

    def test_plan_replay_and_durable_journal(self):
        data = request('upgrade.plan', version='1.0.8')
        with patch.object(self.agent, 'signed', return_value=True) as signed:
            first = self.agent.handle(data)
            self.assertEqual(first, agent.Agent(self.agent.state).handle(data))
            signed.assert_called_once()
        data['parameters']['version'] = '1.0.9'
        with self.assertRaises(ValueError):
            self.agent.handle(data)
        self.assertEqual(first, self.agent.read('plan-' + first['plan']))

    def test_unsigned_refused(self):
        with patch.object(self.agent, 'signed', return_value=False):
            plan = self.agent.handle(request('upgrade.plan', version='1.0.8'))
        self.assertEqual('unsigned', plan['status'])
        with self.assertRaises(ValueError):
            self.agent.handle(request('upgrade.start', version='1.0.8', plan=plan['plan']))

    def test_start_replay_and_busy(self):
        with patch.object(self.agent, 'signed', return_value=True), patch('agent.run') as spawn:
            plan = self.agent.handle(request('upgrade.plan', version='1.0.8'))
            start = request('upgrade.start', version='1.0.8', plan=plan['plan'])
            first = self.agent.handle(start)
            self.assertEqual(first, self.agent.handle(start))
            self.assertEqual(first, self.agent.handle(request('upgrade.start', version='1.0.8', plan=plan['plan'])))
            spawn.assert_called_once()
            self.assertEqual('/usr/bin/systemd-run', spawn.call_args.args[0][0])
            other = self.agent.handle(request('upgrade.plan', version='1.0.9'))
            with self.assertRaises(ValueError):
                self.agent.handle(request('upgrade.start', version='1.0.9', plan=other['plan']))
        with patch('agent.run', return_value='active\n'):
            entry = self.agent.handle(request('operation.status', operation=first['operation']))
        self.assertEqual('queued', entry['phase'])
        self.assertIsNone(entry['exit_status'])

    def test_an_upgrade_a_restart_of_the_server_ended_has_failed_and_does_not_block(self):
        with patch.object(self.agent, 'signed', return_value=True), patch('agent.run') as run:
            plan = self.agent.handle(request('upgrade.plan', version='1.0.8'))
            self.agent.handle(request('upgrade.start', version='1.0.8', plan=plan['plan']))
            self.agent.save('operation-' + plan['plan'], {**self.agent.read('operation-' + plan['plan']), 'phase': 'running'})
            run.return_value = 'activating\n'
            status = self.agent.handle(request('operation.status', operation=plan['plan']))
            self.assertEqual('running', status['phase'])
            run.return_value = 'inactive\n'
            status = self.agent.handle(request('operation.status', operation=plan['plan']))
            self.assertEqual(('failed', 1), (status['phase'], status['exit_status']))
            self.assertIn('Run the upgrade again', status['logs'][-1])
            other = self.agent.handle(request('upgrade.plan', version='1.0.9'))
            self.agent.handle(request('upgrade.start', version='1.0.9', plan=other['plan']))
        self.assertEqual('queued', self.agent.read('operation-' + other['plan'])['phase'])

    def test_failed_start_does_not_block_later_upgrades(self):
        with patch.object(self.agent, 'signed', return_value=True),                 patch('agent.run', side_effect=OSError('no systemd-run')):
            plan = self.agent.handle(request('upgrade.plan', version='1.0.8'))
            with self.assertRaises(OSError):
                self.agent.handle(request('upgrade.start', version='1.0.8', plan=plan['plan']))
        self.assertEqual('failed', self.agent.read('operation-' + plan['plan'])['phase'])
        with patch.object(self.agent, 'signed', return_value=True), patch('agent.run') as spawn:
            other = self.agent.handle(request('upgrade.plan', version='1.0.9'))
            self.agent.handle(request('upgrade.start', version='1.0.9', plan=other['plan']))
            spawn.assert_called_once()

    def test_signature_checks_are_cached(self):
        with patch.object(self.agent, 'signed', return_value=True) as signed:
            self.agent.handle(request('upgrade.plan', version='1.0.8'))
            self.agent.handle(request('upgrade.plan', version='1.0.8'))
        signed.assert_called_once()

    def test_sanitization_and_bounds(self):
        lines = ['normal'] * 250 + ['password=bad', 'Authorization: Bearer x', 'https://signed.example.com/x', '\x1bcontrol']
        result = agent.sanitized(lines, 200)
        self.assertEqual(200, len(result))
        self.assertEqual('control', result[-1])
        self.assertNotIn('password', json.dumps(result))

    def test_rate_limit(self):
        with patch.object(self.agent, 'collect_health', return_value={}):
            for _ in range(60):
                self.agent.handle(request())
            with self.assertRaises(ValueError):
                self.agent.handle(request())

    def test_uncertain_operation_never_restarted(self):
        operation = str(uuid.uuid4())
        self.agent.save('operation-' + operation, {'phase': 'running'})
        with patch('agent.subprocess.Popen') as spawn:
            self.agent.execute(operation)
            spawn.assert_not_called()


class ComposeAgentTests(unittest.TestCase):
    PROJECT = {'COMPOSE_PROJECT_NAME': 'panel', 'PROXMOTION_PROJECT_DIR': 'C:\\srv\\panel'}

    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.agent = agent.ComposeAgent(pathlib.Path(self.directory.name))
        self.upgrades = ''
        self.calls = []

    def docker(self, arguments, timeout=15):
        self.calls.append(arguments)
        if arguments[1] == 'inspect' and arguments[-1] == socket.gethostname():
            return '\n'.join([json.dumps({'com.docker.compose.project': 'panel'}), json.dumps(
                [{'Destination': '/var/run/docker.sock', 'Source': '/var/run/docker.sock'},
                 {'Destination': '/project', 'Source': self.PROJECT['PROXMOTION_PROJECT_DIR']}]), 'sha256:self'])
        if arguments[1:3] == ['ps', '--all']:
            return 'a\nb\nc\nd\ne\n'
        if arguments[1] == 'inspect':
            return ('web False running 0 0 \nworker False restarting 7 1 \nmigrate False exited 0 0 \n'
                    'migrate True running 0 0 \nmariadb False running 0 0 unhealthy\n')
        if arguments[1] == 'version':
            return '29.10.2\n'
        return self.upgrades if arguments[1] == 'ps' else ''

    def start(self):
        plan = self.agent.handle(request('upgrade.plan', version='1.0.8'))['plan']
        self.agent.handle(request('upgrade.start', version='1.0.8', plan=plan))
        return plan

    def test_the_upgrade_runs_in_a_container_of_its_own(self):
        with patch('agent.run', side_effect=self.docker):
            plan = self.start()
        spawned = self.calls[-1]
        self.assertEqual(['run', '--detach', '--rm', '--name', 'proxmotion-upgrade-' + plan], spawned[1:6])
        self.assertEqual(['sha256:self', '--run', plan], spawned[-3:])
        for name, value in self.PROJECT.items():
            self.assertIn(name + '=' + value, spawned)

    def test_a_signature_is_checked_before_the_start(self):
        with patch('agent.run', side_effect=self.docker):
            self.start()
        checks = [call for call in self.calls if call[0] == agent.COMMAND]
        self.assertEqual([[agent.COMMAND, 'upgrade', '--compose', '--verify-release', '--version', '1.0.8']] * 2, checks)

    def test_an_upgrade_whose_container_is_gone_has_failed_and_does_not_block(self):
        with patch('agent.run', side_effect=self.docker):
            plan = self.start()
            self.upgrades = 'abc\n'
            self.assertEqual('queued', self.agent.handle(request('operation.status', operation=plan))['phase'])
            other = self.agent.handle(request('upgrade.plan', version='1.0.8'))['plan']
            with self.assertRaises(ValueError):
                self.agent.handle(request('upgrade.start', version='1.0.8', plan=other))
            self.upgrades = ''
            entry = self.agent.handle(request('operation.status', operation=plan))
            self.assertEqual(('failed', 1), (entry['phase'], entry['exit_status']))
            self.assertIn('is gone', entry['logs'][-1])
            self.start()

    def test_the_upgrade_verifies_the_images_in_the_project_directory(self):
        operation = str(uuid.uuid4())
        self.agent.save('operation-' + operation, {'phase': 'queued', 'target': '1.0.8', 'logs': []})
        process = Mock(stdout=Mock(readline=Mock(side_effect=[b'Pulling\n', b''])), wait=Mock(return_value=0))
        with patch('agent.subprocess.run') as preflight, patch('agent.subprocess.Popen', return_value=process) as spawn, \
                patch.dict('agent.os.environ', {**self.PROJECT, 'APP_KEY': 'x'}):
            self.agent.execute(operation)
        self.assertEqual([agent.COMMAND, 'upgrade', '--compose', '--verify-images', '--version', '1.0.8'], spawn.call_args.args[0])
        self.assertEqual('/project', spawn.call_args.kwargs['cwd'])
        self.assertEqual('panel', spawn.call_args.kwargs['env']['COMPOSE_PROJECT_NAME'])
        self.assertNotIn('APP_KEY', spawn.call_args.kwargs['env'])
        self.assertIn('agent:preflight', preflight.call_args.args[0])
        self.assertEqual('succeeded', self.agent.read('operation-' + operation)['phase'])

    def test_health_names_the_services_like_a_native_install(self):
        self.agent.project_directory = self.directory.name
        with patch('agent.run', side_effect=self.docker), \
                patch('agent.ComposeAgent.itself', return_value=(self.PROJECT, 'sha256:self')):
            health = self.agent.handle(request())
        services = health['services']
        self.assertEqual('29.10.2', health['docker'])
        self.assertEqual({'web': 'active', 'proxmotion-worker': 'restarting', 'mariadb': 'unhealthy'},
                         {name: service['ActiveState'] for name, service in services.items()})
        self.assertEqual('7', services['proxmotion-worker']['NRestarts'])


if __name__ == '__main__':
    unittest.main()
