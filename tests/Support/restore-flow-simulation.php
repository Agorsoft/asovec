<?php
// Standalone service-flow simulation. No Laravel, native SQL clients or real database.
// Execute directly with PHP, not through Pest.
namespace Illuminate\Support\Facades {
    class DB {
        public static function connection() { return new \FakeConnection; }
        public static function purge() {}
    }
}
namespace Symfony\Component\Process {
    class Process {
        public const OUT='out';
        private $input;
        private string $output='';
        private bool $success=true;
        public function __construct(private array $args, ...$rest) {}
        public function setTimeout($t) {}
        public function setInput($in) {$this->input=$in;}
        public function run($cb=null) {
            if (in_array('--version',$this->args,true)) $this->output='mysqldump MySQL 8.4';
            elseif (str_contains(implode(' ',$this->args),'--execute=')) $this->output=json_encode($GLOBALS['identity']);
            elseif (basename($this->args[0])==='mysqldump') $this->output="FAKE_STATE:".$GLOBALS['state'];
            else {
                ++$GLOBALS['imports'];
                $sql=stream_get_contents($this->input);
                if ($GLOBALS['failImports']>0) {--$GLOBALS['failImports'];$GLOBALS['state']='partial';$this->success=false;}
                else $GLOBALS['state']=substr($sql,strlen('FAKE_STATE:'));
            }
            if ($cb && $this->output!=='') $cb(self::OUT,$this->output);
            return $this->success?0:1;
        }
        public function getOutput(){return $this->output;}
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
    $GLOBALS['state']='original';$GLOBALS['failImports']=0;$GLOBALS['imports']=0;$GLOBALS['down']=false;
    function config($k,$d=null){return match($k){'app.key'=>'test-key','app.maintenance.driver'=>'file','updates.mysqldump_binary'=>$GLOBALS['storage'].'/mysqldump','updates.mysql_binary'=>$GLOBALS['storage'].'/mysql',default=>$d};}
    function storage_path($p){return $GLOBALS['storage'].'/'.$p;}
    function base_path($p=''){return dirname(__DIR__, 2).($p?'/'.$p:'');}
    function app(){return new class {function isDownForMaintenance(){return $GLOBALS['down'];}};}
    class FakeConnection {
        function getConfig(){return ['host'=>'127.0.0.1','port'=>3306,'database'=>'isolated_test','username'=>'tester','password'=>'fake','prefix'=>'','options'=>[]];}
        function getDriverName(){return 'mysql';}
        function selectOne($sql,$args=[]){if(str_contains($sql,'JSON_ARRAY'))return (object)['backup_identity'=>json_encode($GLOBALS['identity'])]; if(str_contains($sql,'SHOW CREATE TABLE')) return (object)['Create Table'=>'CREATE TABLE `migrations` (`id` int) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4'];return (object)['n'=>0];}
        function select($sql,$args=[]){return [(object)['name'=>'migrations','type'=>'BASE TABLE','engine'=>'InnoDB']];}
        function table($t){return new class {function orderBy($k){return $this;}function get(){return $this;}function all(){return [(object)['id'=>1,'migration'=>'test','batch'=>1]];}};}
    }
    foreach(['BackupSafetyException','DatabaseBackupBinary','AppVersion','DatabaseNativeConnection','DatabaseBackupManifest','DatabaseBackup','DatabaseRestore'] as $name)require base_path('app/Services/'.$name.'.php');
    foreach(['mysql','mysqldump'] as $file){file_put_contents($GLOBALS['storage'].'/'.$file,'');chmod($GLOBALS['storage'].'/'.$file,0700);}
    function check($condition,$name){if(!$condition)throw new \Exception('FAIL '.$name);echo "OK $name\n";}
    function reject($fn,$name){try{$fn();}catch(\App\Services\BackupSafetyException $e){echo "OK $name: {$e->getMessage()}\n";return;}throw new \Exception('FAIL '.$name);}
    try {
    $b=new \App\Services\DatabaseBackup;$r=new \App\Services\DatabaseRestore($b);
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
    } finally {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($GLOBALS['storage'],FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir($GLOBALS['storage']);
    }
}
