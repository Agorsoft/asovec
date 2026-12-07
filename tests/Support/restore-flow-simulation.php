<?php
// Standalone service-flow simulation. No Laravel, native SQL clients or real database.
// Execute directly with PHP, not through Pest.
namespace Illuminate\Support\Facades {
    class DB {
        public static function connection() { return new \FakeConnection; }
        public static function purge() {}
        public static function transaction($fn) { return $fn(); }
        public static function table($name) { return new class($name) {
            public function __construct(private string $name) {}
            public function exists() { return $this->name === 'jobs' && $GLOBALS['jobs']; }
            public function delete() { if ($this->name === 'sessions') $GLOBALS['sessions_cleared']++; }
            public function update($data) { if ($this->name === 'users' && array_key_exists('remember_token',$data)) $GLOBALS['tokens_cleared']++; }
        }; }
    }
    class Schema {
        public static function hasTable($table) { return true; }
        public static function hasColumn($table,$column) { return true; }
    }
    class Artisan {
        public static function call($command) { if ($command==='down') $GLOBALS['down']=true; elseif ($command==='up') $GLOBALS['down']=false; else throw new \Exception('Unexpected command'); return 0; }
    }
}
namespace Symfony\Component\Process {
    class Process {
        public const OUT='out';
        private $input;
        private string $output='';
        private bool $success=true;
        public function __construct(private array $args, ...$rest) {}
        public function setTimeout($t) {return $this;}
        public function setInput($in) {$this->input=$in;}
        public function run($cb=null) {
            if (in_array('-r',$this->args,true)) $this->output='cli|'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
            elseif ($this->args[0]==='/bin/sh') $this->output=''; // simulate detached launch; run() is invoked explicitly below
            elseif (in_array('--version',$this->args,true)) $this->output=in_array($GLOBALS['storage'].'/composer.php',$this->args,true)?'Composer version 2.8.0':'mysqldump MySQL 8.4';
            elseif (str_contains(implode(' ',$this->args),'--execute=')) $this->output=json_encode($GLOBALS['identity']);
            elseif (basename($this->args[0])==='mysqldump') $this->output="FAKE_STATE:".$GLOBALS['state'];
            else {
                ++$GLOBALS['imports'];
                $sql=stream_get_contents($this->input);
                if ($GLOBALS['failImports']>0) {--$GLOBALS['failImports'];$GLOBALS['state']='partial';$this->success=false;}
                else {$GLOBALS['state']=substr($sql,strlen('FAKE_STATE:'));$GLOBALS['jobs']=$GLOBALS['state']==='old with jobs';}
            }
            if ($cb && $this->output!=='') $cb(self::OUT,$this->output);
            return $this->success?0:1;
        }
        public function getOutput(){return $this->output;}
        public function getErrorOutput(){return '';}
        public function clearOutput(){$this->output='';}
        public function clearErrorOutput(){}
        public function isSuccessful(){return $this->success;}
        public function isRunning(){return false;}
        public function stop($t){}
    }
}
namespace {
    $GLOBALS['storage']=sys_get_temp_dir().'/asovec-harness-'.bin2hex(random_bytes(6));
    mkdir($GLOBALS['storage'],0700);
    $GLOBALS['identity']=['isolated_test','localhost',3306,'8.4.2','tester@localhost',1,'/tmp/test.sock'];
    $GLOBALS['state']='original';$GLOBALS['failImports']=0;$GLOBALS['imports']=0;$GLOBALS['down']=false;$GLOBALS['jobs']=false;$GLOBALS['sessions_cleared']=0;$GLOBALS['tokens_cleared']=0;
    function config($k,$d=null){return match($k){'app.key'=>'test-key','app.maintenance.driver'=>'file','session.driver'=>'database','session.table'=>'sessions','database.default'=>'mysql','queue.default'=>'sync','updates.php_binary'=>PHP_BINARY,'updates.composer_binary'=>$GLOBALS['storage'].'/composer.php','updates.mysqldump_binary'=>$GLOBALS['storage'].'/mysqldump','updates.mysql_binary'=>$GLOBALS['storage'].'/mysql',default=>$d};}
    function storage_path($p=''){return $GLOBALS['storage'].'/'.$p;}
    function base_path($p=''){return dirname(__DIR__, 2).($p?'/'.$p:'');}
    function app_path($p=''){return base_path('app/'.$p);}
    function config_path($p=''){return base_path('config/'.$p);}
    function public_path($p=''){return base_path('public/'.$p);}
    function request(){return new class {function isSecure(){return true;}};}
    function app(){return new class {function isDownForMaintenance(){return $GLOBALS['down'];}};}
    class FakeConnection {
        function getConfig(){return ['host'=>'127.0.0.1','port'=>3306,'database'=>'isolated_test','username'=>'tester','password'=>'fake','prefix'=>'','options'=>[]];}
        function getDriverName(){return 'mysql';}
        function selectOne($sql,$args=[]){if(str_contains($sql,'VERSION() AS version'))return (object)['version'=>'8.4.2'];if(str_contains($sql,'JSON_ARRAY'))return (object)['backup_identity'=>json_encode($GLOBALS['identity'])]; if(str_contains($sql,'SHOW CREATE TABLE')) return (object)['Create Table'=>'CREATE TABLE `migrations` (`id` int) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4'];return (object)['n'=>0];}
        function select($sql,$args=[]){return [(object)['name'=>'migrations','type'=>'BASE TABLE','engine'=>'InnoDB']];}
        function table($t){return new class {function orderBy($k){return $this;}function get(){return $this;}function all(){return [(object)['id'=>1,'migration'=>'test','batch'=>1]];}};}
    }
    foreach(['BackupSafetyException','DatabaseBackupBinary','AppVersion','DatabaseNativeConnection','DatabaseBackupManifest','DatabaseBackup','WebRestoreGate','DatabaseRestore','WebDatabaseRestore','EnvironmentDiagnostics'] as $name)require base_path('app/Services/'.$name.'.php');
    foreach(['mysql','mysqldump','composer.php'] as $file){file_put_contents($GLOBALS['storage'].'/'.$file,'');chmod($GLOBALS['storage'].'/'.$file,0700);}
    function check($condition,$name){if(!$condition)throw new \Exception('FAIL '.$name);echo "OK $name\n";}
    function reject($fn,$name){try{$fn();}catch(\App\Services\BackupSafetyException $e){echo "OK $name: {$e->getMessage()}\n";return;}throw new \Exception('FAIL '.$name);}
    try {
    $b=new \App\Services\DatabaseBackup;$r=new \App\Services\DatabaseRestore($b);
    $diagnostic = new \App\Services\EnvironmentDiagnostics(new \App\Services\WebDatabaseRestore($r,$b));
    $report = $diagnostic->report();
    $statuses = array_column($report,'status','label');
    check($statuses['Conexión SQL']==='ok' && $statuses['PHP CLI compatible']==='ok' && $statuses['Composer 2']==='ok' && $statuses['Ejecutable de volcado']==='ok' && $statuses['Cliente SQL y destino']==='ok' && $statuses['Estructura SQL restaurable']==='ok','diagnostics reports successful simulated native probes');
    check($GLOBALS['imports']===0 && !$GLOBALS['down'] && !is_dir(storage_path('app/private/asovec-backups')) && $GLOBALS['state']==='original','diagnostics does not import, dump or enable maintenance');
    check(!str_contains(json_encode($report),'test-key') && !str_contains(json_encode($report),'isolated_test') && !str_contains(json_encode($report),'tester@localhost'),'diagnostics omits connection and key secrets');
    $GLOBALS['jobs']=true;
    check(array_column($diagnostic->report(),'status','label')['Sesiones, mantenimiento y colas']==='error','diagnostics flags pending jobs');
    $GLOBALS['jobs']=false;
    $name=$b->create();check(count($b->listing())===1,'create manifest and dump');
    $r->check($name);check($GLOBALS['imports']===0,'check does not import');
    $path=$b->path($name);$original=file_get_contents($path);file_put_contents($path,'changed');reject(fn()=>$r->check($name),'reject tampering');file_put_contents($path,$original);
    reject(fn()=>$r->restore($name,'RESTAURAR isolated_test'),'maintenance required');
    $GLOBALS['down']=true;$GLOBALS['state']='newer';reject(fn()=>$r->restore($name,'wrong'),'confirmation required');
    $result=$r->restore($name,'RESTAURAR isolated_test');check($result['status']==='restored'&&$GLOBALS['state']==='original'&&!$b->hasPendingRestore()&&count($b->listing())===2,'restore and preserve prior copy');
    $GLOBALS['state']='changed again';$GLOBALS['failImports']=1;
    $result=$r->restore($name,'RESTAURAR isolated_test');check($result['status']==='rolled_back'&&$GLOBALS['state']==='changed again'&&!$b->hasPendingRestore(),'automatic rollback');
    $GLOBALS['state']='before interruption';$GLOBALS['failImports']=2;
    reject(fn()=>$r->restore($name,'RESTAURAR isolated_test'),'failed rollback retains pending marker');check($b->hasPendingRestore()&&$GLOBALS['state']==='partial','pending marker retained');
    reject(fn()=>$b->create(),'pending blocks new backup');reject(fn()=>$b->delete($name),'pending blocks deletion');
    $result=$r->recover('RESTAURAR isolated_test');check($result['status']==='recovered'&&$GLOBALS['state']==='before interruption'&&!$b->hasPendingRestore(),'explicit recovery');
    check($GLOBALS['down'],'maintenance stays enabled');

    // Web flow: simulated detached child, no real HTTP, database or native SQL client.
    $GLOBALS['down']=false;
    $web=new \App\Services\WebDatabaseRestore($r,$b);
    $gate=\App\Services\WebRestoreGate::class;
    $manifest=\App\Services\DatabaseBackupManifest::class;
    $restoreClass=\App\Services\DatabaseRestore::class;
    check($restoreClass::compatibleVersion('1.5.0','1.5.1') && ! $restoreClass::compatibleVersion('1.4.0','1.5.1') && ! $restoreClass::compatibleVersion('1.5.1','1.5.0'),'explicit patch compatibility only');
    check($restoreClass::compatibleVersion('1.5.0','1.6.0') && $restoreClass::compatibleVersion('1.5.1','1.6.0') && ! $restoreClass::compatibleVersion('1.4.0','1.6.0') && ! $restoreClass::compatibleVersion('1.6.0','1.5.1'),'1.6.0 compatibility allowlist');
    // Seal a real simulated 1.5.0 manifest with same target and schema, without changing SQL.
    $data=$manifest::read($path);$data['app_version']='1.5.0';$data['hmac']=$manifest::sign($data,$manifest::key());$manifest::write($path.'.json',$data);
    $r->check($name);check(true,'signed 1.5.0 backup accepted on current version');
    reject(fn()=>$web->queue($name,'wrong'),'web rejects wrong destination');
    $GLOBALS['jobs']=true;reject(fn()=>$web->queue($name,'RESTAURAR isolated_test'),'web rejects pending jobs');$GLOBALS['jobs']=false;
    $http=$gate::lock('http',LOCK_SH);check(is_resource($http),'HTTP holds shared lock');
    $token=$web->queue($name,'RESTAURAR isolated_test');$id=explode('.',$token)[0];
    check($gate::active() && $web::status($token)['phase']==='queued','private queue and status created');
    check($web::status($id.'.'.str_repeat('0',64))===null,'wrong status capability rejected');
    check($gate::lock('http',LOCK_EX)===null,'worker cannot enter during active HTTP request');
    reject(fn()=>$gate::writer(fn()=>null),'scheduled writer blocked');
    reject(fn()=>$web->queue($name,'RESTAURAR isolated_test'),'duplicate web request blocked');
    reject(fn()=>$b->create(),'new manual backup blocked during web restore');
    reject(fn()=>$b->delete($name),'delete blocked during web restore');
    $gate::unlock($http);
    $GLOBALS['state']='newer web';
    check($web->run($id)===0 && $GLOBALS['state']==='original' && !$GLOBALS['down'] && !$gate::active() && $web::status($token)['phase']==='restored','web worker restores and releases maintenance');
    check($GLOBALS['sessions_cleared']===1 && $GLOBALS['tokens_cleared']===1,'old sessions and remember tokens invalidated');
    check($web->run($id)===1,'completed request cannot be replayed');
    $token=$web->queue($name,'RESTAURAR isolated_test');$id=explode('.',$token)[0];
    file_put_contents($path,'altered');$imports=$GLOBALS['imports'];
    check($web->run($id)===1 && $web::status($token)['phase']==='failed' && !$gate::active() && !$GLOBALS['down'] && $GLOBALS['imports']===$imports,'web rejects changed SQL before maintenance/import');file_put_contents($path,$original);
    $GLOBALS['state']='web prior';$GLOBALS['failImports']=1;
    $token=$web->queue($name,'RESTAURAR isolated_test');$id=explode('.',$token)[0];
    check($web->run($id)===1 && $web::status($token)['phase']==='rolled_back' && $GLOBALS['state']==='web prior' && !$GLOBALS['down'] && !$gate::active(),'web rollback returns prior data and reopens application');
    $GLOBALS['state']='web prior after double failure';$GLOBALS['failImports']=2;
    $token=$web->queue($name,'RESTAURAR isolated_test');$id=explode('.',$token)[0];
    check($web->run($id)===1 && $web::status($token)['phase']==='blocked' && $GLOBALS['down'] && $gate::active() && $b->hasPendingRestore(),'double failure remains blocked');
    reject(fn()=>$web->release('LIBERAR isolated_test'),'cannot release while recovery pending');
    $r->recover('RESTAURAR isolated_test');
    reject(fn()=>$web->release('wrong'),'wrong emergency confirmation rejected');
    $web->release('LIBERAR isolated_test');
    check($GLOBALS['down'] && !$gate::active() && !$b->hasPendingRestore() && $GLOBALS['state']==='web prior after double failure' && $web::status($token)['phase']==='released','manual recovery and explicit release keep maintenance');
    $GLOBALS['down']=false;
    $GLOBALS['state']='old with jobs';$GLOBALS['jobs']=true;$jobCopy=$b->create();
    $GLOBALS['state']='newer without jobs';$GLOBALS['jobs']=false;
    $token=$web->queue($jobCopy,'RESTAURAR isolated_test');$id=explode('.',$token)[0];
    check($web->run($id)===1 && $web::status($token)['phase']==='rolled_back' && $GLOBALS['state']==='newer without jobs' && !$GLOBALS['jobs'] && !$gate::active() && !$GLOBALS['down'],'historical queued work triggers rollback before maintenance release');
    check(count($web::history())===5 && !array_key_exists('token_hash',$web::history()[0]),'history omits status secret');

    } finally {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($GLOBALS['storage'],FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir($GLOBALS['storage']);
    }
}
