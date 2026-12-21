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
        entry = self.agent.handle(request('operation.status', operation=first['operation']))
        self.assertEqual('queued', entry['phase'])
        self.assertIsNone(entry['exit_status'])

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


if __name__ == '__main__':
    unittest.main()
