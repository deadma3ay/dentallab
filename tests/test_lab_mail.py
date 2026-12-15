"""Synthetic transports only. No account or network required."""
import json
import runpy
import sys
import unittest
from unittest.mock import patch, MagicMock
from pathlib import Path
from email.message import EmailMessage

ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT / 'server'))
import lab_mail

account=dict(address="lab@example.test",provider="netangels",password="test",lab="local")
uid="10000000-0000-4000-8000-000000000001"
cursor=dict(version=1,uid=40,requested={uid:"supplier@example.test"},test=uid,connection="sample")
message=dict(id=uid,subject="Запрос счёта",recipient="supplier@example.test",body="Только тест")

def inbox(raw):
    mock=MagicMock()
    mock.response.side_effect=lambda name:(name,[b'1' if name=="UIDVALIDITY" else b'42'])
    def call(command,*args):
        if command=="SEARCH":
            return "OK",[b'37 41']
        assert args[0]=="41" and "BODY.PEEK" in args[1]
        return "OK",[(b'RFC822.SIZE 500',raw)]
    mock.uid.side_effect=call
    return mock

class MailTest(unittest.TestCase):
    @patch("lab_mail.smtplib.SMTP")
    def test_submit(self,transport):
        session=transport.return_value
        session.quit.side_effect=OSError()
        self.assertEqual(lab_mail.submit(account,message)["status"],"ok")
        calls=[m[0] for m in session.method_calls]
        self.assertEqual(calls[:3],["starttls","login","send_message"])
        sent=session.send_message.call_args.args[0]
        self.assertEqual(sent["From"],account["address"])
        self.assertEqual(sent["Message-ID"],"<"+uid+"@example.test>")
        session.send_message.side_effect=ConnectionError()
        self.assertEqual(lab_mail.submit(account,message)["status"],"unknown")
        self.assertEqual(session.send_message.call_count,2)

    @patch("lab_mail.subprocess.run")
    def test_poll(self,dispatch):
        box=inbox(b"")
        self.assertEqual(lab_mail.inspect(box,account,None)["uid"],41)
        box.uid.assert_not_called()
        self.assertEqual(lab_mail.inspect(box,account,dict(cursor,version=2))["uid"],41)
        box.uid.assert_not_called()
        raw=("From: lab@example.test\r\nMessage-ID: <dental-test-"+uid+"@example.test>\r\n\r\n").encode()
        self.assertTrue(lab_mail.inspect(inbox(raw),account,cursor)["received"])
        folded = raw.replace(b"Message-ID: ", b"Message-ID:\r\n ").replace(b">\r\n", b"> \r\n")
        self.assertTrue(lab_mail.inspect(inbox(folded),account,cursor)["received"])
        for invalid in [folded.replace(b"lab@", b"other@"), folded.replace(b"test-1", b"test-2")]:
            self.assertFalse(lab_mail.inspect(inbox(invalid),account,cursor)["received"])
        for sender,ref in [('wrong@example.test',uid),('supplier@example.test','wrong')]:
            box=inbox(f"From: {sender}\r\nIn-Reply-To: <{ref}@example.test>\r\n\r\n".encode())
            self.assertEqual(lab_mail.inspect(box,account,cursor)["uid"],41)
            self.assertEqual(box.uid.call_count,2)
        dispatch.assert_not_called()
        mail=EmailMessage()
        mail['From']='supplier@example.test'
        mail['In-Reply-To']='<'+uid+'@example.test>'
        mail.add_attachment(b'%PDF-1.6\n%%EOF',maintype="application",subtype="pdf",filename="invoice.pdf")
        box=inbox(mail.as_bytes())
        lab_mail.inspect(box,account,cursor)
        self.assertEqual(dispatch.call_count,1)
        data=json.loads(dispatch.call_args.kwargs['input'])
        self.assertEqual(data['connection_id'],'sample')
        self.assertEqual(data['mailbox_lab'],'local')
        self.assertEqual(data['files'][0]['name'],'invoice.pdf')

if __name__=="__main__":
    if sys.platform=="win32":
        # The older importer only needs fcntl for its standalone polling entry point.
        sys.modules['fcntl']=MagicMock()
    unittest.main()
