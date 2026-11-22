import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

source = Path(__file__).resolve().parents[2] / 'docker/drupal-runner/retire-heal-loop.py'
spec = importlib.util.spec_from_file_location('retire_loop', source)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class RetirementTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.root = Path(self.directory.name)
        self.pending = self.root / 'pending'

    def tearDown(self):
        self.directory.cleanup()

    def process(self, pid, parent='1', args=None):
        process = self.root / str(pid)
        process.mkdir()
        args = args or [b'bash', b'/usr/local/bin/lifna-entrypoint', b'apache2-foreground']
        (process / 'cmdline').write_bytes(b'\0'.join(args) + b'\0')
        (process / 'status').write_text('PPid:\t' + parent + '\n')
        return process

    def test_only_exact_orphan_installer_loop_is_selected(self):
        self.assertTrue(module.is_installer_loop(self.process(22)))
        self.assertFalse(module.is_installer_loop(self.process(1)))
        self.assertFalse(module.is_installer_loop(self.process(23, parent='9')))
        self.assertFalse(module.is_installer_loop(self.process(24, args=[b'apache2', b'-DFOREGROUND'])))
        self.assertFalse(module.is_installer_loop(self.process(25, args=[b'bash', b'-c', b'/usr/local/bin/lifna-entrypoint apache2-foreground'])))

    @patch.object(module.os, 'pidfd_open', return_value=123)
    @patch.object(module.os, 'close')
    @patch.object(module.signal, 'pidfd_send_signal')
    def test_stops_matching_loop_using_pinned_process_handle(self, send, close, opened):
        self.process(22)
        module.retire(self.root, self.pending)
        opened.assert_called_once_with(22)
        send.assert_called_once_with(123, module.signal.SIGTERM)
        close.assert_called_once_with(123)

    @patch.object(module.os, 'pidfd_open')
    def test_pending_install_is_preserved(self, opened):
        self.process(22)
        self.pending.touch()
        module.retire(self.root, self.pending)
        opened.assert_not_called()

    @patch.object(module.os, 'pidfd_open', side_effect=ProcessLookupError)
    def test_exited_process_is_harmless(self, opened):
        self.process(22)
        module.retire(self.root, self.pending)

    @patch.object(module.os, 'close')
    @patch.object(module.signal, 'pidfd_send_signal')
    def test_rechecks_identity_after_opening_handle(self, send, close):
        process = self.process(22)
        def open_handle(pid):
            (process / 'cmdline').write_bytes(b'apache2\0-DFOREGROUND\0')
            return 123
        with patch.object(module.os, 'pidfd_open', side_effect=open_handle):
            module.retire(self.root, self.pending)
        send.assert_not_called()
        close.assert_called_once_with(123)


if __name__ == '__main__':
    unittest.main()
