"""Cross-check new journal results against the previous release on a disposable DB."""
import hashlib
from pathlib import Path


def instrument(prior):
    raw = prior.read_bytes().replace(b"\r\n", b"\n")
    if hashlib.sha256(raw).hexdigest() != "2da391c6eccf18e60ae21a90cc65227c1561d810f5b4a26000d6206e14965b22":
        raise RuntimeError("Expected server/journal.php from 9c6f8f0")
    src = raw.decode()
    old = src[src.index("function journalRows("):src.index("function journalAction(")]
    current = Path("server/journal.php")
    if not Path.cwd().as_posix().startswith("/tmp/dental-check-") or not Path("socket").is_dir():
        raise RuntimeError("Disposable directory required")
    current.write_text(current.read_text().replace("function journalRows(", "function candidateRows(")
        + "\n" + old.replace("function journalRows(", "function previousRows(") + """
function verifyJournalResponse(PDO $db,array $user,array $params,array $actual): void {
    $expected=previousRows($db,$user,$params);
    $canonical=function($value) use (&$canonical) {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value);
        return array_map($canonical,$value);
    };
    if ($canonical($actual)!==$canonical($expected)) {
        file_put_contents("mismatch.json",json_encode([$params,$expected,$actual],JSON_UNESCAPED_UNICODE));
        throw new RuntimeException("Mismatch in journal result");
    }
    file_put_contents("compared.log",isset($params['id'])?"card\\n":"list\\n",FILE_APPEND|LOCK_EX);
}
function journalRows(PDO $db,array $user,array $params): array {
    $actual=candidateRows($db,$user,$params);
    verifyJournalResponse($db,$user,$params,$actual);
    if (isset($params['id'])) {
        $scope=['filter'=>'all','anchor'=>$params['id']];
        verifyJournalResponse($db,$user,$scope,candidateRows($db,$user,$scope));
    }
    return $actual;
}
""", encoding="utf-8")


def results():
    if Path("mismatch.json").is_file():
        import json
        params, expected, actual = json.loads(Path("mismatch.json").read_text())
        def differences(a,b,path):
            if type(a) is not type(b):
                print(path, str(a)[:70], str(b)[:70])
            elif isinstance(a,dict):
                for key in a.keys()|b.keys():
                    differences(a.get(key),b.get(key),path+"."+key)
            elif isinstance(a,list):
                if len(a)!=len(b):
                    print(path,len(a),len(b))
                for i,(left,right) in enumerate(zip(a,b)):
                    differences(left,right,path+"["+str(i)+"]")
            elif a!=b:
                print(path,str(a)[:70],str(b)[:70])
        differences(expected,actual,"result")
        raise RuntimeError("Journal comparison failed")
    if Path("compared.log").is_file():
        log = Path("compared.log").read_text().splitlines()
        print("Verified against 9c6f8f0:", log.count("list"), "lists,", log.count("card"), "cards")
