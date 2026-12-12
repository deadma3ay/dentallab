"""Deterministic tests for the updater. No network, production files or schedule changes."""
import fcntl
import io
from pathlib import Path
import shutil
import sys
import tarfile
import tempfile
import time
import unittest
from unittest.mock import patch

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/"scripts"))
import cad_signatures as checker


class Updates(unittest.TestCase):
    def setUp(self):
        area=tempfile.TemporaryDirectory()
        self.addCleanup(area.cleanup)
        home=Path(area.name)
        for key,value in dict(HOME=home,DB=home/"db",STORE=home/"store",STATE=home/"store/updates.json").items():
            changed=patch.object(checker,key,value)
            changed.start()
            self.addCleanup(changed.stop)
        checker.DB.mkdir()
        checker.STORE.mkdir()
        self.home=home
        self.now=int(time.time())
        for name in checker.NAMES:
            self.write(checker.DB,name,8,self.now-86400)
        self.stage=home/"stage"
        shutil.copytree(checker.DB,self.stage)
        self.write(self.stage,"daily",9,self.now-3600)

    def write(self,folder,name,version,ts):
        (folder/(name+".cvd")).write_bytes(f"ClamAV-VDB:date:{version}:1:2:hash:signature:name:{ts}".encode().ljust(512)+b"sample")

    def test_schedule(self):
        (self.home/"on-activity").touch()
        with patch.object(sys,"argv",["test","--activity"]),patch.object(checker,"update") as run:
            with (checker.STORE/"update.lock").open("ab") as lock:
                fcntl.flock(lock,fcntl.LOCK_EX)
                self.assertEqual(checker.main(),0)
                run.assert_not_called()
            run.return_value=("freshclam",False)
            self.assertEqual(checker.main(),0)
            last=checker.read()
            self.assertEqual(last["trigger"],"activity")
            self.assertEqual(last["result"],"checked")
            self.assertEqual(checker.main(),0)
            self.assertEqual(run.call_count,1)
            with patch.object(checker.time,"time",return_value=last["started"]+86400):
                run.side_effect=ValueError("test")
                self.assertEqual(checker.main(),1)
                self.assertEqual(checker.main(),0)
                failed=checker.read()
                self.assertEqual(failed["checked"],last["checked"])
                self.assertEqual(failed["result"],"failed")
                self.assertEqual(run.call_count,2)

    def test_candidate(self):
        before=checker.identity()
        with patch.object(checker,"verify",side_effect=ValueError("bad signature")):
            with self.assertRaises(ValueError):
                checker.stage_candidate(self.stage,self.now)
        self.assertEqual(before,checker.identity())
        with patch.object(checker,"verify"),patch.object(checker,"shell") as run:
            run.return_value.returncode=2
            with self.assertRaises(ValueError):
                checker.stage_candidate(self.stage,self.now)
            self.assertEqual(before,checker.identity())
            run.return_value.returncode=0
            self.assertTrue(checker.stage_candidate(self.stage,self.now))
            self.assertEqual(checker.current()["daily"],(9,self.now-3600))
            with self.assertRaises(ValueError):
                checker.stage_candidate(self.stage,self.now)
            self.assertEqual(checker.current()["daily"],(9,self.now-3600))

    def test_fallback(self):
        with patch.object(checker,"primary",return_value=False),patch.object(checker,"vendor_image",return_value=False) as image:
            self.assertEqual(checker.update({},False),("image",False))
            image.assert_called_once()

    def test_invalid_archive(self):
        archive=io.BytesIO()
        with tarfile.open(fileobj=archive,mode="w:gz") as payload:
            item=tarfile.TarInfo("var/lib/clamav/daily.cvd")
            item.type=tarfile.SYMTYPE
            item.linkname="../../unexpected"
            payload.addfile(item)
        archive.seek(0)
        with self.assertRaises(ValueError):
            checker.extract(archive,self.home)
        self.assertFalse((self.home/"daily.cvd").is_symlink())


if __name__=="__main__":
    unittest.main()
