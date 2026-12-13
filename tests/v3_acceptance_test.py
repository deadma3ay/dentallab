"""Safety and reporting checks. These tests use no server or database."""
import contextlib
import io
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import v3_acceptance as app


class Acceptance(unittest.TestCase):
    def test_explicit_mode(self):
        for args in ([], ["--isolated"], ["--synthetic","--isolated"], ["--synthetic","--pg-bin","pg"]):
            with self.subTest(args=args), patch("sys.argv",["qa",*args]), \
                    patch.object(app,"fingerprint") as probe, patch.object(app,"deployed_probe") as build, \
                    contextlib.redirect_stderr(io.StringIO()), self.assertRaises(SystemExit) as failure:
                app.run()
            self.assertEqual(failure.exception.code,2)
            probe.assert_not_called()
            build.assert_not_called()

    def test_scanner_scope(self):
        with tempfile.TemporaryDirectory() as folder:
            root=Path(folder).resolve()
            tools=root/"tooling"
            tools.mkdir()
            binary=tools/"clamscan"
            binary.touch()
            paths=dict(binary=str(binary),certs=str(tools),database=str(tools),library_path=str(tools))
            with patch.object(app.subprocess,"check_output") as call:
                call.return_value=json.dumps(dict(paths,extra="not-for-copy"))
                config=app.scanner_paths(root)
                self.assertEqual(len(config.splitlines()),4)
                self.assertNotIn("not-for-copy",config)
                for invalid in (None,dict(paths,database=str(root)),dict(paths,binary=str(tools))):
                    call.return_value=json.dumps(invalid)
                    with self.assertRaises(RuntimeError):
                        app.scanner_paths(root)

    def simulate(self,versions,stop=False):
        def fake(root,pg,version,verify):
            verify("Смена",lambda:None)
            if stop:
                def fail():
                    raise RuntimeError("private fixture data")
                verify("Г",fail)
            else:
                for name in "ГАБВ":
                    verify(name,lambda:None)

        stream=io.StringIO()
        with patch("sys.argv",["qa","--isolated","--pg-bin","pg"]), \
                patch.object(app,"fingerprint") as live, patch.object(app,"scenarios") as public, \
                patch.object(app,"isolated",side_effect=fake), patch.object(app,"deployed_probe") as build, \
                contextlib.redirect_stdout(stream):
            build.return_value.side_effect=[("entry",v) for v in versions]
            if stop or len(set(versions))>1:
                with self.assertRaises(RuntimeError):
                    app.run()
            else:
                app.run()
        live.assert_not_called()
        public.assert_not_called()
        line=stream.getvalue().splitlines()[-1]
        self.assertNotIn("private fixture data",line)
        self.assertTrue(line.startswith("DENTAL_V3_RESULT "))
        return json.loads(line.split(" ",1)[1])

    def test_only_complete_on_stable_release(self):
        result=self.simulate("aaaaaaa")
        self.assertTrue(result["ok"])
        self.assertEqual([s["name"] for s in result["steps"]],["Смена","Г","А","Б","В"])
        for versions,where in [("ab","Смена"),("aaab","А"),("aaaaaab","final")]:
            result=self.simulate(versions)
            self.assertFalse(result["ok"])
            self.assertEqual(result["stage"],where)

    def test_stop_after_failed_step(self):
        result=self.simulate("aa",stop=True)
        self.assertFalse(result["ok"])
        self.assertEqual(result["stage"],"Г")
        self.assertEqual([s["name"] for s in result["steps"]],["Смена"])


if __name__=="__main__":
    unittest.main()
