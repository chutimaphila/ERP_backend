<?php

declare(strict_types=1);

/** Opt-in final storage acceptance. Never included in the default test suite. */
$baseEnvironment = [
    'APP_ENV' => 'local',
    'SIGNATURE_STORAGE_CLI_DATABASE' => 'safeop_signature_test_18b7ab209d',
    'SIGNATURE_STORAGE_PATH' => 'C:\\Users\\pompu\\AppData\\Local\\Temp\\safeop-signature-storage-1e71bb5331bb438f856db9cf63c9e872',
];
foreach ($baseEnvironment as $name => $value) { $_ENV[$name] = $value; $_SERVER[$name] = $value; putenv($name . '=' . $value); }
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../config/signature_storage.php';
require_once __DIR__ . '/../objects/UserSignatureFileStorage.php';

const FINAL_TEST_DB = 'safeop_signature_test_18b7ab209d';
const FINAL_TEST_HOST = '127.0.0.1';
const FINAL_TEST_PORT = 3307;
const FINAL_TEST_STORAGE = 'C:\\Users\\pompu\\AppData\\Local\\Temp\\safeop-signature-storage-1e71bb5331bb438f856db9cf63c9e872';

function finalAssert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function finalUuid(): string { $v = bin2hex(random_bytes(16)); return substr($v,0,8).'-'.substr($v,8,4).'-4'.substr($v,13,3).'-a'.substr($v,17,3).'-'.substr($v,20,12); }
function finalImage(int $seed): string
{
    $im = imagecreatetruecolor(8, 7); finalAssert($im !== false, 'GD image allocation failed.');
    imagefill($im, 0, 0, imagecolorallocate($im, ($seed*43)%255, ($seed*89)%255, ($seed*127)%255));
    ob_start(); $ok = imagepng($im); $bytes = ob_get_clean(); imagedestroy($im);
    finalAssert($ok && is_string($bytes) && (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) === 'image/png', 'Synthetic PNG generation failed.');
    return $bytes;
}
function finalJpeg(int $seed): string
{
    $im=imagecreatetruecolor(8,7);finalAssert($im!==false,'GD JPEG allocation failed.');imagefill($im,0,0,imagecolorallocate($im,($seed*31)%255,($seed*71)%255,($seed*113)%255));ob_start();$ok=imagejpeg($im,null,88);$bytes=ob_get_clean();imagedestroy($im);finalAssert($ok&&is_string($bytes)&&(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)==='image/jpeg','Synthetic JPEG generation failed.');return $bytes;
}
function finalDb(string $schema): PDO
{
    $cfg = DatabaseConfig::fromEnvironment();
    return new PDO('mysql:host=127.0.0.1;port=3307;dbname='.$schema.';charset=utf8mb4', $cfg->username(), $cfg->password(), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
}
function finalEnv(string $schema, string $storage): array
{
    $cfg=DatabaseConfig::fromEnvironment();
    return array_merge(is_array(getenv()) ? getenv() : [], $GLOBALS['baseEnvironment'], ['SIGNATURE_STORAGE_CLI_DATABASE'=>$schema,'SIGNATURE_STORAGE_PATH'=>$storage,'DB_HOST'=>'127.0.0.1','DB_PORT'=>'3307','DB_USERNAME'=>$cfg->username(),'DB_PASSWORD'=>$cfg->password()]);
}
function finalCli(string $schema, string $storage, array $args, ?array $environment=null): array
{
    $command=[PHP_BINARY,'-d','variables_order=EGPCS',__DIR__.'/../database/user-signature-storage.php',...$args];
    $out=tempnam(sys_get_temp_dir(),'sig-final-out-'); $err=tempnam(sys_get_temp_dir(),'sig-final-err-');
    finalAssert(is_string($out)&&is_string($err),'Cannot create CLI log files.');
    $proc=proc_open($command,[0=>['pipe','r'],1=>['file',$out,'w'],2=>['file',$err,'w']],$pipes,dirname(__DIR__),$environment??finalEnv($schema,$storage));
    finalAssert(is_resource($proc),'Cannot launch migration CLI.'); fclose($pipes[0]); $deadline=microtime(true)+45; $exit=null;
    do {$status=proc_get_status($proc);if(!$status['running']){$exit=(int)$status['exitcode'];break;}if(microtime(true)>=$deadline){proc_terminate($proc);$exit=124;break;}usleep(50000);}while(true);
    $close=proc_close($proc);if($exit===null||$exit<0)$exit=$close;
    $stdout=is_file($out)?(string)file_get_contents($out):'';$stderr=is_file($err)?(string)file_get_contents($err):'';@unlink($out);@unlink($err);
    return ['exit'=>$exit,'stdout'=>trim($stdout),'stderr'=>trim($stderr)];
}
function finalUtility(string $script,string $schema,string $storage,array $args,?array $environment=null): array
{
    $command=[PHP_BINARY,'-d','variables_order=EGPCS',__DIR__.'/../database/'.$script,...$args];$out=tempnam(sys_get_temp_dir(),'sig-final-util-out-');$err=tempnam(sys_get_temp_dir(),'sig-final-util-err-');finalAssert(is_string($out)&&is_string($err),'Cannot create utility output logs.');$proc=proc_open($command,[0=>['pipe','r'],1=>['file',$out,'w'],2=>['file',$err,'w']],$pipes,dirname(__DIR__),$environment??finalEnv($schema,$storage));finalAssert(is_resource($proc),'Cannot launch isolated storage utility.');fclose($pipes[0]);$deadline=microtime(true)+45;$exit=null;do{$status=proc_get_status($proc);if(!$status['running']){$exit=(int)$status['exitcode'];break;}if(microtime(true)>=$deadline){proc_terminate($proc);$exit=124;break;}usleep(50000);}while(true);$close=proc_close($proc);if($exit===null||$exit<0)$exit=$close;$stdout=is_file($out)?(string)file_get_contents($out):'';$stderr=is_file($err)?(string)file_get_contents($err):'';@unlink($out);@unlink($err);return ['exit'=>$exit,'stdout'=>trim($stdout),'stderr'=>trim($stderr)];
}
function finalWaitingUpdate(PDO $db): bool
{
    foreach($db->query("SELECT trx_query FROM information_schema.INNODB_TRX WHERE trx_state='LOCK WAIT'")->fetchAll(PDO::FETCH_COLUMN) as $sql) if(is_string($sql)&&stripos($sql,'UPDATE user_signatures SET signature_filename')!==false)return true;
    return false;
}
function finalManifest(string $root): array
{
    $m=[];foreach(new DirectoryIterator($root) as $e){if($e->isDot())continue;finalAssert($e->isFile()&&!$e->isLink(),'Unexpected storage entry.');$m[$e->getFilename()]=['size'=>$e->getSize(),'sha'=>hash_file('sha256',$e->getPathname())];}ksort($m);return $m;
}
function finalPrepareFileOnlySchema(PDO $db): void
{
    $before=$db->query('SELECT ID,signature_image,signature_filename,file_size,mime_type,CDATE,UDATE FROM user_signatures ORDER BY ID')->fetchAll();
    $columns=$db->query("SELECT COLUMN_NAME,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='".FINAL_TEST_DB."' AND TABLE_NAME='user_signatures'")->fetchAll(PDO::FETCH_KEY_PAIR);
    if(!array_key_exists('signature_storage_mode',$columns)){
        $db->exec('ALTER TABLE user_signatures MODIFY COLUMN signature_image MEDIUMBLOB NULL, ADD COLUMN signature_storage_mode VARCHAR(16) NOT NULL DEFAULT \'blob\' AFTER mime_type');
        $db->exec("UPDATE user_signatures SET signature_storage_mode='dual' WHERE signature_image IS NOT NULL AND signature_filename IS NOT NULL AND file_size IS NOT NULL");
    }
    $columns=$db->query("SELECT COLUMN_NAME,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='".FINAL_TEST_DB."' AND TABLE_NAME='user_signatures'")->fetchAll(PDO::FETCH_KEY_PAIR);
    finalAssert(($columns['signature_image']??null)==='YES'&&array_key_exists('signature_storage_mode',$columns),'Additive file-only schema migration did not take effect.');
    $after=$db->query('SELECT ID,signature_image,signature_filename,file_size,mime_type,CDATE,UDATE FROM user_signatures ORDER BY ID')->fetchAll();
    finalAssert(count($before)===count($after),'Schema migration changed signature record count.');
    foreach($before as $i=>$row){$next=$after[$i];$same=(string)$row['ID']===(string)$next['ID']&&$row['CDATE']===$next['CDATE']&&$row['UDATE']===$next['UDATE']&&($row['signature_image']===null)==($next['signature_image']===null)&&($row['signature_image']===null||hash('sha256',$row['signature_image'])===hash('sha256',$next['signature_image']));finalAssert($same,'Schema migration changed a BLOB or timestamp for synthetic row '.(string)$row['ID'].'.');}
    echo 'File-only schema migration PASS: rows='.count($after).'; BLOB hashes and timestamps unchanged; signature_image nullable; storage marker present.'.PHP_EOL;
}
function finalRunTx06(PDO $db,string $storage,array $env): void
{
    $baseline=finalCli(FINAL_TEST_DB,$storage,['migrate','--execute','--maintenance-window=ACK','--batch-size=1'],$env);finalAssert($baseline['exit']===0,'TX-06 preflight migration failed.');
    finalAssert((int)$db->query('SELECT COUNT(*) FROM user_signatures WHERE signature_filename IS NULL AND file_size IS NULL')->fetchColumn()===0,'TX-06 requires no preexisting legacy rows.');
    $created=[];$insert=$db->prepare('INSERT INTO user_signatures(email,m365_oid,signature_name,signature_image,signature_filename,file_size,mime_type) VALUES(:e,:o,:n,:b,NULL,NULL,\'image/png\')');
    for($i=1;$i<=2;$i++){$image=finalImage(500+random_int(1,50000));$insert->bindValue(':e','tx06-'.bin2hex(random_bytes(6)).'@example.invalid');$insert->bindValue(':o',finalUuid());$insert->bindValue(':n','Synthetic TX-06 batch '.$i);$insert->bindValue(':b',$image,PDO::PARAM_LOB);$insert->execute();$created[]=['id'=>(int)$db->lastInsertId(),'bytes'=>$image,'sha'=>hash('sha256',$image)];}
    $locker=finalDb(FINAL_TEST_DB);$locker->beginTransaction();$lock=$locker->prepare('SELECT ID FROM user_signatures WHERE ID=:id FOR UPDATE');$lock->execute([':id'=>$created[1]['id']]);finalAssert((int)$lock->fetchColumn()===$created[1]['id'],'TX-06 could not lock second synthetic row.');
    $before=finalManifest($storage);$cmd=[PHP_BINARY,'-d','variables_order=EGPCS',__DIR__.'/../database/user-signature-storage.php','migrate','--execute','--maintenance-window=ACK','--batch-size=1'];$out=tempnam(sys_get_temp_dir(),'sig-tx06-out-');$err=tempnam(sys_get_temp_dir(),'sig-tx06-err-');$proc=proc_open($cmd,[0=>['pipe','r'],1=>['file',$out,'w'],2=>['file',$err,'w']],$pipes,dirname(__DIR__),$env);finalAssert(is_resource($proc),'TX-06 migration child failed to start.');fclose($pipes[0]);$committed=false;$orphan=null;
    try{
        $deadline=microtime(true)+20;
        do{$q=$db->prepare('SELECT signature_filename,file_size,signature_image,CDATE,UDATE FROM user_signatures WHERE ID=:id');$q->execute([':id'=>$created[0]['id']]);$first=$q->fetch();if(is_array($first)&&is_string($first['signature_filename'])){finalAssert((int)$first['file_size']===strlen($created[0]['bytes'])&&hash('sha256',$first['signature_image'])===$created[0]['sha']&&hash_file('sha256',$storage.DIRECTORY_SEPARATOR.$first['signature_filename'])===$created[0]['sha'],'TX-06 first committed row integrity failed.');$committed=true;break;} $s=proc_get_status($proc);finalAssert($s['running']&&microtime(true)<$deadline,'TX-06 CLI did not commit the first row in time.');usleep(50000);}while(true);
        $deadline=microtime(true)+20;
        do{$files=finalManifest($storage);foreach(array_diff(array_keys($files),array_keys($before)) as $name)if($files[$name]['sha']===$created[1]['sha']){$orphan=$name;break;}if(is_string($orphan)&&finalWaitingUpdate($db))break;$s=proc_get_status($proc);finalAssert($s['running']&&microtime(true)<$deadline,'TX-06 CLI did not reach the second-row conditional UPDATE wait.');usleep(50000);}while(true);
        finalAssert(is_string($orphan),'TX-06 second snapshot file was not created.');$interruptStatus=proc_get_status($proc);finalAssert($interruptStatus['running']===true,'TX-06 migration CLI was not running at the confirmed lock wait.');proc_terminate($proc);$until=microtime(true)+4;do{$s=proc_get_status($proc);if(!$s['running'])break;usleep(50000);}while(microtime(true)<$until);if(($s['running']??false)===true)proc_terminate($proc,9);$stop=proc_close($proc);$proc=null;$locker->rollBack();
        $firstAfter=$db->query('SELECT signature_filename,file_size,signature_image FROM user_signatures WHERE ID='.(int)$created[0]['id'])->fetch();$secondAfter=$db->query('SELECT signature_filename,file_size,signature_image FROM user_signatures WHERE ID='.(int)$created[1]['id'])->fetch();
        finalAssert(is_array($firstAfter)&&hash('sha256',$firstAfter['signature_image'])===$created[0]['sha']&&hash_file('sha256',$storage.DIRECTORY_SEPARATOR.$firstAfter['signature_filename'])===$created[0]['sha'],'TX-06 committed first row was not preserved.');
        finalAssert(is_array($secondAfter)&&$secondAfter['signature_filename']===null&&$secondAfter['file_size']===null&&hash('sha256',$secondAfter['signature_image'])===$created[1]['sha'],'TX-06 interrupted second row changed unexpectedly.');
        $afterInterrupt=finalManifest($storage);$orphanSha=$afterInterrupt[$orphan]['sha']??'missing';finalAssert(isset($afterInterrupt[$orphan])&&$orphanSha===$created[1]['sha'],'TX-06 orphan file was not retained or changed (file='.$orphan.', expected='.$created[1]['sha'].', actual='.$orphanSha.').');
        $rerun=finalCli(FINAL_TEST_DB,$storage,['migrate','--execute','--maintenance-window=ACK','--batch-size=1'],$env);finalAssert($rerun['exit']===0,'TX-06 safe migration rerun failed: '.$rerun['stderr']);$verify=finalCli(FINAL_TEST_DB,$storage,['verify','--batch-size=1'],$env);finalAssert($verify['exit']===0,'TX-06 final verify failed.');
        echo "TX-06 PASS: first row committed; second file created before conditional metadata update; CLI confirmed running at lock wait and proc_terminate was issued (proc_close={$stop}); orphan retained; rerun exit={$rerun['exit']}; verify exit={$verify['exit']}.\n";
    }finally{if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}if($locker->inTransaction())$locker->rollBack();@unlink($out);@unlink($err);}
}

function finalRunBackupRestore(PDO $source,string $sourceStorage,array $env): void
{
    $schema='safeop_signature_test_restore_'.bin2hex(random_bytes(5));finalAssert(preg_match('/\Asafeop_signature_test_[a-z0-9_]{1,32}\z/',$schema)===1,'Restore schema name invalid.');
    $exists=$source->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=:n');$exists->execute([':n'=>$schema]);finalAssert((int)$exists->fetchColumn()===0,'Restore schema already exists.');
    $rows=[];$tables=$source->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);sort($tables);finalAssert($tables===['user_signatures','users'],'Unexpected objects in disposable source database; refusing backup.');
    foreach($tables as $table){$create=$source->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM);finalAssert(is_array($create)&&is_string($create[1]??null),'Could not read test table DDL.');$rows[$table]=['ddl'=>$create[1],'rows'=>$source->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC)];}
    $backupRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'safeop-signature-backup-'.bin2hex(random_bytes(8));$restoreStorage=$backupRoot.DIRECTORY_SEPARATOR.'storage';finalAssert(mkdir($backupRoot,0700),'Could not create backup directory.');finalAssert(mkdir($restoreStorage,0700),'Could not create restore storage.');
    foreach(new DirectoryIterator($sourceStorage) as $entry){if($entry->isDot())continue;finalAssert($entry->isFile()&&!$entry->isLink(),'Unexpected source storage entry.');finalAssert(copy($entry->getPathname(),$restoreStorage.DIRECTORY_SEPARATOR.$entry->getFilename()),'Could not back up synthetic storage file.');}
    foreach($rows as &$tableData)foreach($tableData['rows'] as &$record)foreach($record as &$value)if(is_string($value))$value=['__base64'=>base64_encode($value)];unset($value,$record,$tableData);
    $backupFile=$backupRoot.DIRECTORY_SEPARATOR.'database-backup.json';$json=json_encode($rows,JSON_THROW_ON_ERROR);finalAssert(file_put_contents($backupFile,$json,LOCK_EX)===strlen($json),'Could not write synthetic database backup.');$decoded=json_decode((string)file_get_contents($backupFile),true,512,JSON_THROW_ON_ERROR);
    $sourceCount=(int)$source->query('SELECT COUNT(*) FROM user_signatures')->fetchColumn();$sourceRows=$source->query('SELECT ID,signature_image,signature_filename,file_size,mime_type,CDATE,UDATE FROM user_signatures ORDER BY ID')->fetchAll(PDO::FETCH_ASSOC);
    $source->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$restore=finalDb($schema);
    foreach($decoded as $table=>$data){$restore->exec($data['ddl']);foreach($data['rows'] as $record){$columns=array_keys($record);$quoted=implode(',',array_map(static fn($v)=>'`'.$v.'`',$columns));$marks=implode(',',array_fill(0,count($columns),'?'));$insert=$restore->prepare('INSERT INTO `'.$table.'` ('.$quoted.') VALUES ('.$marks.')');$values=[];foreach($record as $value)$values[]=is_array($value)&&isset($value['__base64'])?base64_decode($value['__base64'],true):$value;$insert->execute($values);}}
    $restoreEnv=array_merge($env,['SIGNATURE_STORAGE_CLI_DATABASE'=>$schema,'SIGNATURE_STORAGE_PATH'=>$restoreStorage]);$verify=finalCli($schema,$restoreStorage,['verify','--batch-size=1'],$restoreEnv);finalAssert($verify['exit']===0,'Restored environment verify failed: '.$verify['stdout'].' '.$verify['stderr']);
    $restoredRows=$restore->query('SELECT ID,signature_image,signature_filename,file_size,mime_type,CDATE,UDATE FROM user_signatures ORDER BY ID')->fetchAll(PDO::FETCH_ASSOC);finalAssert(count($restoredRows)===$sourceCount&&count($restoredRows)===count($sourceRows),'Backup restore count mismatch.');
    foreach($sourceRows as $index=>$row){$copy=$restoredRows[$index];foreach(['ID','signature_filename','file_size','mime_type','CDATE','UDATE'] as $key)finalAssert((string)$copy[$key]===(string)$row[$key],'Backup restore metadata mismatch at record index '.$index.'.');finalAssert(hash('sha256',$copy['signature_image'])===hash('sha256',$row['signature_image']),'Backup restore BLOB hash mismatch.');if(is_string($row['signature_filename']))finalAssert(hash_file('sha256',$sourceStorage.DIRECTORY_SEPARATOR.$row['signature_filename'])===hash_file('sha256',$restoreStorage.DIRECTORY_SEPARATOR.$copy['signature_filename']),'Backup restore file hash mismatch.');}
    echo 'BACKUP-RESTORE PASS: schema='.$schema.' records='.$sourceCount.' verify exit='.$verify['exit'].'; backup='.$backupFile.'; restored storage='.$restoreStorage.PHP_EOL;
}

function finalRunDiagnostics(PDO $db,string $storage,array $env): void
{
    $storageObject=new UserSignatureFileStorage($storage);$oid=finalUuid();$blob=finalImage(random_int(1,2000));$filename=$storageObject->write($blob,'image/png');$insert=$db->prepare("INSERT INTO user_signatures(email,m365_oid,signature_name,signature_image,signature_filename,file_size,mime_type,signature_storage_mode) VALUES(:email,:oid,'Synthetic diagnostics',:blob,:filename,:size,'image/png','dual')");$insert->bindValue(':email','diagnostic-'.bin2hex(random_bytes(6)).'@example.invalid');$insert->bindValue(':oid',$oid);$insert->bindValue(':blob',$blob,PDO::PARAM_LOB);$insert->bindValue(':filename',$filename);$insert->bindValue(':size',strlen($blob),PDO::PARAM_INT);$insert->execute();$id=(int)$db->lastInsertId();
    $getRow=static function()use($db,$id):array{$q=$db->prepare('SELECT ID,signature_image,signature_filename,file_size,mime_type,signature_storage_mode,CDATE,UDATE FROM user_signatures WHERE ID=:id');$q->execute([':id'=>$id]);$v=$q->fetch();finalAssert(is_array($v),'Diagnostic fixture disappeared.');return $v;};
    $runVerify=static function(string $counter,int $expected=1)use($storage,$env):array{$result=finalCli(FINAL_TEST_DB,$storage,['verify','--batch-size=1'],$env);finalAssert($result['exit']===2,'Diagnostic verify should report integrity issue: '.$result['stdout']);finalAssert(preg_match('/^'.preg_quote($counter,'/').'='.$expected.'\r?$/m',$result['stdout'])===1,'Diagnostic counter '.$counter.' was inaccurate: '.$result['stdout']);return $result;};
    $recover=static function(string $label)use($storage,$env):void{$result=finalCli(FINAL_TEST_DB,$storage,['reconcile','--execute','--maintenance-window=ACK','--batch-size=1'],$env);finalAssert($result['exit']===0&&preg_match('/repaired=1/',$result['stdout'])===1,$label.' reconciliation did not repair exactly one row: '.$result['stdout'].' '.$result['stderr']);$verify=finalCli(FINAL_TEST_DB,$storage,['verify','--batch-size=1'],$env);finalAssert($verify['exit']===0,$label.' final verification failed.');};

    $update=$db->prepare('UPDATE user_signatures SET signature_filename=:name WHERE ID=:id');$missingName=bin2hex(random_bytes(16)).'.png';$update->execute([':name'=>$missingName,':id'=>$id]);$runVerify('missing');$recover('missing-file');
    $row=$getRow();$path=$storage.DIRECTORY_SEPARATOR.$row['signature_filename'];$original=$row['signature_image'];$corrupt=str_repeat("x",strlen($original));finalAssert(file_put_contents($path,$corrupt,LOCK_EX)===strlen($corrupt),'Could not create same-size synthetic corrupted image.');$runVerify('corrupted_image');$beforeMigrate=$row['signature_filename'];$migrate=finalCli(FINAL_TEST_DB,$storage,['migrate','--execute','--maintenance-window=ACK','--batch-size=1'],$env);finalAssert($migrate['exit']===2&&$getRow()['signature_filename']===$beforeMigrate&&file_get_contents($path)===$corrupt,'Ordinary migration silently repaired the corrupted file.');$recover('corrupted-image');
    $row=$getRow();$update=$db->prepare('UPDATE user_signatures SET file_size=:size WHERE ID=:id');$update->execute([':size'=>(int)$row['file_size']+1,':id'=>$id]);$runVerify('size_mismatch');$recover('file-size-mismatch');
    $row=$getRow();$jpeg=finalJpeg(random_int(1,2500));$path=$storage.DIRECTORY_SEPARATOR.$row['signature_filename'];finalAssert(file_put_contents($path,$jpeg,LOCK_EX)===strlen($jpeg),'Could not create MIME mismatch fixture.');$update=$db->prepare('UPDATE user_signatures SET file_size=:size WHERE ID=:id');$update->execute([':size'=>strlen($jpeg),':id'=>$id]);$runVerify('mime_mismatch');$recover('mime-mismatch');
    $row=$getRow();$replacement=null;for($seed=2501;$seed<2700;$seed++){$candidate=finalImage($seed);if(strlen($candidate)===strlen($row['signature_image'])&&!hash_equals(hash('sha256',$candidate),hash('sha256',$row['signature_image']))){$replacement=$candidate;break;}}finalAssert(is_string($replacement),'Could not create a same-size synthetic hash mismatch.');$path=$storage.DIRECTORY_SEPARATOR.$row['signature_filename'];finalAssert(file_put_contents($path,$replacement,LOCK_EX)===strlen($replacement),'Could not create hash mismatch fixture.');$runVerify('hash_mismatch');$recover('hash-mismatch');
    $final=finalCli(FINAL_TEST_DB,$storage,['verify','--batch-size=1'],$env);finalAssert($final['exit']===0,'Diagnostic acceptance final verify failed.');echo "Diagnostic classification PASS: missing, corrupted_image, size_mismatch, mime_mismatch and hash_mismatch were detected; reconcile repaired each; final verify exit=0.\n";
}

function finalRunCleanup(PDO $source,array $baseEnv): void
{
    $schema='safeop_signature_test_cleanup_'.bin2hex(random_bytes(5));$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'safeop-signature-cleanup-test-'.bin2hex(random_bytes(8));
    $source->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$source->exec('CREATE TABLE `'.$schema.'`.user_signatures LIKE `'.FINAL_TEST_DB.'`.user_signatures');finalAssert(mkdir($root,0700),'Could not provision disposable cleanup storage.');$db=finalDb($schema);$db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');$storage=new UserSignatureFileStorage($root);$image=finalImage(random_int(2701,4500));$referenced=$storage->write($image,'image/png');$referencedPath=$root.DIRECTORY_SEPARATOR.$referenced;$created=date('Y-m-d H:i:s');$oid=finalUuid();$insert=$db->prepare("INSERT INTO user_signatures(email,m365_oid,signature_name,signature_image,signature_filename,file_size,mime_type,signature_storage_mode,CDATE,UDATE) VALUES(:email,:oid,'cleanup reference',NULL,:filename,:size,'image/png','file_only',:cdate,:udate)");$insert->execute([':email'=>'cleanup-'.bin2hex(random_bytes(5)).'@example.invalid',':oid'=>$oid,':filename'=>$referenced,':size'=>strlen($image),':cdate'=>$created,':udate'=>$created]);
    $orphan=$storage->write(finalImage(random_int(4501,6500)),'image/png');$orphanPath=$root.DIRECTORY_SEPARATOR.$orphan;touch($referencedPath,time()-90000);touch($orphanPath,time()-90000);$recent=$storage->write(finalImage(random_int(6501,8500)),'image/png');$recentPath=$root.DIRECTORY_SEPARATOR.$recent;$unknown='cleanup-unknown-'.bin2hex(random_bytes(4)).'.txt';file_put_contents($root.DIRECTORY_SEPARATOR.$unknown,'synthetic unknown');$unsafe='not-a-generated-signature-'.bin2hex(random_bytes(4)).'.png';file_put_contents($root.DIRECTORY_SEPARATOR.$unsafe,'synthetic unsafe name');$directory=$root.DIRECTORY_SEPARATOR.'unknown-directory';mkdir($directory);$sentinel=sys_get_temp_dir().DIRECTORY_SEPARATOR.'safeop-cleanup-sentinel-'.bin2hex(random_bytes(6));file_put_contents($sentinel,'synthetic external sentinel');$symlink=$root.DIRECTORY_SEPARATOR.bin2hex(random_bytes(16)).'.png';$symlinkSupported=@symlink($sentinel,$symlink);$hardlink=$root.DIRECTORY_SEPARATOR.bin2hex(random_bytes(16)).'.png';$hardlinkSupported=@link($sentinel,$hardlink);
    $env=array_merge($baseEnv,['SIGNATURE_STORAGE_CLI_DATABASE'=>$schema,'SIGNATURE_STORAGE_PATH'=>$root]);$manifest=static function()use($root):array{$result=[];foreach(new DirectoryIterator($root) as $e){if($e->isDot())continue;if($e->isLink())$result[$e->getFilename()]=['type'=>'symlink','target'=>readlink($e->getPathname())];elseif($e->isFile())$result[$e->getFilename()]=['type'=>'file','size'=>$e->getSize(),'sha'=>hash_file('sha256',$e->getPathname())];elseif($e->isDir())$result[$e->getFilename()]=['type'=>'directory'];}ksort($result);return $result;};$initial=$manifest();$dry=finalUtility('user-signature-cleanup.php',$schema,$root,[],$env);finalAssert($dry['exit']===0&&preg_match('/eligible=2/',$dry['stdout'])===1&&preg_match('/referenced=1/',$dry['stdout'])===1&&preg_match('/recent=1/',$dry['stdout'])===1&&preg_match('/deleted=0/',$dry['stdout'])===1,'Cleanup dry-run aggregate counts were incorrect (exit='.$dry['exit'].'): '.$dry['stdout'].' '.$dry['stderr']);finalAssert($manifest()===$initial,'Cleanup dry-run mutated storage.');
    $noAck=finalUtility('user-signature-cleanup.php',$schema,$root,['--execute'],$env);finalAssert($noAck['exit']===64&&$manifest()===$initial,'Cleanup execution did not require both acknowledgements.');
    $badEnv=array_merge($env,['DB_USERNAME'=>'safeop_cleanup_invalid_'.bin2hex(random_bytes(5)),'DB_PASSWORD'=>'invalid-test-only']);$connectionFailure=finalUtility('user-signature-cleanup.php',$schema,$root,['--execute','--maintenance-window=ACK','--writers-stopped-and-drained=ACK'],$badEnv);finalAssert($connectionFailure['exit']===1&&$manifest()===$initial,'Database connection failure did not fail closed.');
    $execute=finalUtility('user-signature-cleanup.php',$schema,$root,['--execute','--maintenance-window=ACK','--writers-stopped-and-drained=ACK'],$env);finalAssert($execute['exit']===0&&preg_match('/deleted=1/',$execute['stdout'])===1&&preg_match('/referenced=1/',$execute['stdout'])===1&&preg_match('/recent=1/',$execute['stdout'])===1,'Cleanup execution counts were incorrect: '.$execute['stdout']);finalAssert(!file_exists($orphanPath)&&is_file($referencedPath)&&is_file($recentPath)&&is_file($root.DIRECTORY_SEPARATOR.$unknown)&&is_file($root.DIRECTORY_SEPARATOR.$unsafe)&&is_dir($directory),'Cleanup removed a protected file or retained the eligible orphan.');if($symlinkSupported)finalAssert(is_link($symlink)&&file_get_contents($sentinel)==='synthetic external sentinel','Cleanup followed or deleted the symlink target.');if($hardlinkSupported)finalAssert(is_file($hardlink)&&file_get_contents($hardlink)==='synthetic external sentinel'&&file_get_contents($sentinel)==='synthetic external sentinel','Cleanup removed a hard link to an external synthetic sentinel.');
    $again=finalUtility('user-signature-cleanup.php',$schema,$root,['--execute','--maintenance-window=ACK','--writers-stopped-and-drained=ACK'],$env);finalAssert($again['exit']===0&&preg_match('/deleted=0/',$again['stdout'])===1,'Cleanup idempotent rerun deleted additional files.');
    echo 'ORPHAN CLEANUP PASS: dry-run immutable; DB failure fail-closed; execution deleted the old unreferenced file only; reference/recent/unknown/unsafe'.($symlinkSupported?'/symlink':'').($hardlinkSupported?'/hardlink':'').' preserved; idempotent rerun deleted=0.'.PHP_EOL;
    echo 'Cleanup isolated schema='.$schema.'; storage='.$root.'; symlink scenario='.($symlinkSupported?'PASS':'NOT TESTED (Windows symlink creation unavailable)').'; hardlink scenario='.($hardlinkSupported?'PASS':'NOT TESTED (hard link unavailable)').PHP_EOL;
}

try{
    $schema=$_ENV['SIGNATURE_STORAGE_CLI_DATABASE']??'';$storage=SignatureStorageConfig::path($_ENV);$cfg=DatabaseConfig::fromEnvironment();
    finalAssert($schema===FINAL_TEST_DB&&$cfg->host()===FINAL_TEST_HOST&&$cfg->port()===FINAL_TEST_PORT,'Refusing non-disposable database target.');
    finalAssert(strtolower(rtrim(str_replace('/','\\',$storage),'\\'))===strtolower(rtrim(str_replace('/','\\',FINAL_TEST_STORAGE),'\\')),'Refusing unexpected storage path.');
    finalAssert(is_dir($storage)&&!is_link($storage),'Disposable storage path is unavailable.');$db=finalDb(FINAL_TEST_DB);finalAssert((int)$db->query('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='.$db->quote(FINAL_TEST_DB))->fetchColumn()===1,'Disposable schema verification failed.');
    $mode=$argv[1]??'';
    if($mode==='schema'){foreach($db->query("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='".FINAL_TEST_DB."' AND TABLE_NAME='user_signatures' ORDER BY ORDINAL_POSITION")->fetchAll() as $column)echo $column['COLUMN_NAME'].' '.$column['COLUMN_TYPE'].' '.$column['IS_NULLABLE'].PHP_EOL;}
    elseif($mode==='prepare-schema')finalPrepareFileOnlySchema($db);
    elseif($mode==='recover-fixture'){$env=finalEnv(FINAL_TEST_DB,$storage);$repair=finalCli(FINAL_TEST_DB,$storage,['reconcile','--execute','--maintenance-window=ACK','--batch-size=1'],$env);finalAssert($repair['exit']===0,'Synthetic fixture recovery failed: '.$repair['stdout'].' '.$repair['stderr']);$verify=finalCli(FINAL_TEST_DB,$storage,['verify','--batch-size=1'],$env);finalAssert($verify['exit']===0,'Synthetic fixture recovery verification failed: '.$verify['stdout']);echo 'Synthetic disposable fixture recovery PASS: '.$repair['stdout'];}
    else{$verify=finalCli(FINAL_TEST_DB,$storage,['verify','--batch-size=1']);finalAssert($verify['exit']===0,'Baseline verify failed: '.$verify['stdout']);if($mode==='tx-06')finalRunTx06($db,$storage,finalEnv(FINAL_TEST_DB,$storage));elseif($mode==='backup-restore')finalRunBackupRestore($db,$storage,finalEnv(FINAL_TEST_DB,$storage));elseif($mode==='diagnostics')finalRunDiagnostics($db,$storage,finalEnv(FINAL_TEST_DB,$storage));elseif($mode==='cleanup')finalRunCleanup($db,finalEnv(FINAL_TEST_DB,$storage));else throw new InvalidArgumentException('Specify tx-06, backup-restore, diagnostics, cleanup, schema, prepare-schema, or recover-fixture.');}
}catch(Throwable $e){fwrite(STDERR,'Final storage acceptance failed: '.$e->getMessage().PHP_EOL.$e->getTraceAsString().PHP_EOL);exit(1);}
