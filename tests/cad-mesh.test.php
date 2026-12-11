<?php
declare(strict_types=1);
require __DIR__.'/../server/core.php';
require __DIR__.'/../server/mesh.php';
require __DIR__.'/../server/cad.php';

$stl="solid fixture\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid fixture\n";
$xyz=[0.0,0.0,0.0,1.0,0.0,0.0,0.0,1.0,0.0];
$binaryStl=str_repeat("\0",80).pack('V',1).pack('g*',0.0,0.0,1.0,...$xyz).pack('v',0);
$header="ply\nformat %s 1.0\ncomment synthetic\nelement vertex 3\nproperty float x\nproperty float y\nproperty float z\n".
    "element face 1\nproperty list uchar int vertex_indices\nend_header\n";
$asciiPly=sprintf($header,'ascii')."0 0 0\n1 0 0\n0 1 0\n3 0 1 2\n";
$binaryPly=sprintf($header,'binary_little_endian').pack('g*',...$xyz).pack('CV*',3,0,1,2);
$bigEndianPly=sprintf($header,'binary_big_endian').pack('G*',...$xyz).pack('CN*',3,0,1,2);
$obj="# fixture\nv 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n";

$scratch=tempnam(sys_get_temp_dir(),'dental-mesh');
try {
    foreach([
        ['stl',$stl,true],['stl',$binaryStl,true],['stl',str_replace('vertex 1','vertex NaN',$stl),false],
        ['ply',$asciiPly,true],['ply',$binaryPly,true],['ply',$bigEndianPly,true],
        ['ply',substr($binaryPly,0,-1),false],['ply',$asciiPly."other\n",false],
        ['obj',$obj,true],['obj',$obj."mtllib fixture.mtl\n",false],['obj','not an OBJ',false],
    ] as [$format,$fixture,$valid]) {
        file_put_contents($scratch,$fixture);
        $allowed=true;
        try { validateMesh($scratch,$format,strlen($fixture)); }
        catch(RequestError $failure) { $allowed=false; }
        if ($allowed!==$valid) throw new RuntimeException('Unexpected result for '.$format);
    }

    $scanner=getenv('DENTAL_TEST_CLAMAV');
    if ($scanner) {
        $db=getenv('DENTAL_TEST_CLAMAV_DB');
        $marker='Dental test-only signature fixture, inert bytes';
        file_put_contents($db.'/dental-test.hdb',md5($marker).':'.strlen($marker).":Dental.TestFixture\n");
        $settings=['binary'=>$scanner,'database'=>$db,'certs'=>getenv('DENTAL_TEST_CLAMAV_CERTS'),
            'library_path'=>getenv('DENTAL_TEST_CLAMAV_LIB')];
        file_put_contents($scratch,$stl);
        scanCadMesh($scratch,$settings);
        file_put_contents($scratch,$marker);
        $caught=false;
        try { scanCadMesh($scratch,$settings); }
        catch(RequestError $failure) { $caught=$failure->getCode()===422; }
        if (!$caught) throw new RuntimeException('The scanner did not reject the inert signature fixture.');
    }
    echo "OK: STL, PLY, OBJ and optional ClamAV validation\n";
} finally {
    unlink($scratch);
}
