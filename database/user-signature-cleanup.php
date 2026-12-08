<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../config/signature_storage.php';

const SIGNATURE_CLEANUP_MINIMUM_AGE_SECONDS = 86400;

function signatureCleanupArguments(array $argv): bool
{
    $execute=false;$maintenance=false;$drained=false;
    foreach(array_slice($argv,1) as $argument){
        if($argument==='--execute')$execute=true;
        elseif($argument==='--maintenance-window=ACK')$maintenance=true;
        elseif($argument==='--writers-stopped-and-drained=ACK')$drained=true;
        elseif($argument==='--dry-run')$execute=false;
        else throw new InvalidArgumentException('Unsupported cleanup argument.');
    }
    if($execute&&(!$maintenance||!$drained))throw new InvalidArgumentException('Execution requires maintenance and drained-writer acknowledgements.');
    return $execute;
}

function signatureCleanupEligibleFile(string $root,string $name): ?array
{
    if(preg_match('/\A[a-f0-9]{32}\.(?:png|jpg)\z/',$name)!==1)return null;
    $path=$root.DIRECTORY_SEPARATOR.$name;
    if(is_link($path)||!is_file($path))return null;
    $real=realpath($path);
    if(!is_string($real)||dirname($real)!==$root||is_link($real))return null;
    $stat=@lstat($path);
    if(!is_array($stat)||(($stat['mode']&0170000)!==0100000)||!isset($stat['nlink'])||(int)$stat['nlink']!==1)return null;
    return ['path'=>$path,'real'=>$real,'stat'=>$stat];
}

try{
    $stage='argument validation';$execute=signatureCleanupArguments($argv);$stage='environment configuration';$config=DatabaseConfig::fromEnvironment();$stage='local target validation';
    if(($_ENV['APP_ENV']??'')!=='local'||!in_array($config->host(),['127.0.0.1','localhost','::1'],true)||$config->port()!==3307)throw new RuntimeException('Refusing non-local database target.');
    $database=$_ENV['SIGNATURE_STORAGE_CLI_DATABASE']??'';
    if(!is_string($database)||preg_match('/\Asafeop_signature_test_[a-z0-9_]{1,32}\z/',$database)!==1)throw new RuntimeException('Disposable test schema is required.');
    $stage='storage root validation';$root=SignatureStorageConfig::path();$realRoot=realpath($root);
    if(!is_string($realRoot)||$realRoot!==$root||is_link($root)||!is_dir($root))throw new RuntimeException('Storage root identity is invalid.');
    $stage='database connection and schema validation';$dsn=sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',$config->host(),$config->port(),$database);
    $db=new PDO($dsn,$config->username(),$config->password(),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $exists=$db->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=:db');$exists->execute([':db'=>$database]);if((int)$exists->fetchColumn()!==1)throw new RuntimeException('Disposable schema identity check failed.');
    $uniqueIndex=$db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=".$db->quote($database)." AND TABLE_NAME='user_signatures' AND COLUMN_NAME='signature_filename' AND NON_UNIQUE=0")->fetchColumn();
    if((int)$uniqueIndex<1)throw new RuntimeException('Unique filename index is required for cleanup rechecks.');
    $stage='file inspection and cleanup';$counts=['seen'=>0,'eligible'=>0,'recent'=>0,'referenced'=>0,'ignored_unknown'=>0,'ignored_unsafe'=>0,'deleted'=>0,'delete_failed'=>0];
    $check=$db->prepare('SELECT ID FROM user_signatures WHERE signature_filename=:filename LIMIT 1 FOR UPDATE');
    foreach(new DirectoryIterator($realRoot) as $entry){
        if($entry->isDot())continue;$counts['seen']++;$name=$entry->getFilename();$path=$realRoot.DIRECTORY_SEPARATOR.$name;
        if($entry->isLink()){$counts['ignored_unsafe']++;continue;}
        if(!$entry->isFile()){$counts['ignored_unknown']++;continue;}
        $candidate=signatureCleanupEligibleFile($realRoot,$name);
        if($candidate===null){$counts['ignored_unknown']++;continue;}
        $stat=$candidate['stat'];
        if(!isset($stat['mtime'])||$stat['mtime']>time()-SIGNATURE_CLEANUP_MINIMUM_AGE_SECONDS){$counts['recent']++;continue;}
        $counts['eligible']++;
        if(!$execute){$check->execute([':filename'=>$name]);if($check->fetchColumn()!==false)$counts['referenced']++;continue;}
        $db->beginTransaction();
        try{
            // Hold the unique-key gap/row lock while the final reference check and unlink occur.
            $check->execute([':filename'=>$name]);
            if($check->fetchColumn()!==false){$counts['referenced']++;$db->commit();continue;}
            $current=signatureCleanupEligibleFile($realRoot,$name);
            if($current===null||$current['real']!==$candidate['real']||$current['stat']['size']!==$stat['size']||$current['stat']['mtime']!==$stat['mtime']||$current['stat']['ino']!==$stat['ino']){$counts['ignored_unsafe']++;$db->rollBack();continue;}
            if(!@unlink($path)){$counts['delete_failed']++;$db->rollBack();continue;}
            $counts['deleted']++;$db->commit();
        }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
    }
    foreach($counts as $key=>$value)echo $key.'='.$value.PHP_EOL;
    if($counts['delete_failed']>0)exit(1);
    exit(0);
}catch (InvalidArgumentException $exception){fwrite(STDERR,"Invalid cleanup arguments.\n");exit(64);}
catch (Throwable $exception){fwrite(STDERR,"Signature cleanup failed safely during ".$stage.'; no unverified file was intentionally deleted.'."\n");exit(1);}
