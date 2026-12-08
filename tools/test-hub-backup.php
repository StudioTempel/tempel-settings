<?php
namespace {
    define('ABSPATH', '/tmp/tempel-central-fixture/site/');
    define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
    @mkdir(WP_CONTENT_DIR, 0700, true);
    function is_wp_error($value) { return false; }
    function wp_remote_retrieve_response_code($response) { return $response['code']; }
    function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
    function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; }
    function is_multisite() { return false; }
    function get_transient($key) { return false; }
    function wp_json_encode($value) { return json_encode($value); }
    function wp_next_scheduled($hook) { return false; }
    function wp_schedule_single_event($time, $hook) { $GLOBALS['scheduled'][] = $hook; }
    function wp_clear_scheduled_hook($hook) { $GLOBALS['cleared'][] = $hook; }
    function check($condition, $message) { if (!$condition) { throw new \RuntimeException($message); } echo "PASS $message\n"; }
}
namespace Tempel {
    class Hub_Client { public static function is_connected() { return $GLOBALS['hub_connected'] ?? true; } }
    class Dropbox_Backup { public const CRON_HOOK='local'; public const SINGLE_HOOK='local_once'; }
    require dirname(__DIR__).'/src/includes/settings/hub-backup.php';
    class TestWorker extends Hub_Backup {
        public array $responses = [];
        public array $calls = [];
        public array $uploads = [];
        public int $builds = 0;
        public string $bytes = 'archive';
        public function __construct() {}
        protected function request(string $method, string $path, string $body = ''): array {
            $this->calls[] = [$method, $path, $body];
            $reply = array_shift($this->responses);
            if ($reply instanceof \Throwable) { throw $reply; }
            if (!is_array($reply)) { throw new \LogicException('Unexpected request '.$path); }
            return $reply;
        }
        protected function upload_to_dropbox(string $url, string $bytes) {
            $this->uploads[] = [$url, $bytes];
            return ['code' => 409];
        }
        protected function build(string $id): string {
            $this->builds++;
            $path = $this->private_base().'/'.$id.'.zip';
            file_put_contents($path, $this->bytes);
            return $path;
        }
    }
    $id='12345678-1234-1234-1234-123456789abc';
    $command=['enabled'=>true,'command'=>['id'=>$id,'status'=>'queued','transport'=>'dropbox-direct-v1']];
    $worker=new TestWorker();
    $worker->bytes=str_repeat('a',Hub_Backup::PART_BYTES).'z';
    $size=strlen($worker->bytes);
    $link = ['upload_url'=>'https://content.dropboxapi.com/apitul/1/test'];
    $worker->responses=[$command,[],['offset'=>0],$link,['offset'=>Hub_Backup::PART_BYTES],$link,['offset'=>$size],['status'=>'completed']];
    $worker->run();
    \check(Hub_Backup::confirmed() && Hub_Backup::state()['status']==='completed','Only Hub-confirmed finish activates central ownership');
    \check(count($worker->uploads) === 2 && strlen($worker->uploads[0][1]) === Hub_Backup::PART_BYTES && $worker->uploads[1][1] === 'z', 'Sends the archive parts only to Dropbox');
    $hash = json_decode($worker->calls[2][2], true)['content_hash'];
    $block_hash = hash('sha256', str_repeat('a', Hub_Backup::CHUNK_BYTES), true);
    \check($hash === hash('sha256', str_repeat($block_hash, 4) . hash('sha256', 'z', true)), 'Uses Dropbox block hash for the full archive');
    $part_metadata = json_decode($worker->calls[3][2], true);
    \check($part_metadata === ['size' => Hub_Backup::PART_BYTES, 'content_hash' => hash('sha256', str_repeat($block_hash, 4))], 'Hub receives part metadata only');
    \check(!isset(Hub_Backup::state()['archive']) && count($GLOBALS['cleared'])===2,'Cleans completed archive and stops local scheduling');

    $GLOBALS['hub_connected'] = false;
    \check(!Hub_Backup::confirmed(), 'Disconnect immediately permits local scheduling');
    $worker->release_ownership();
    $GLOBALS['hub_connected'] = true;
    \check(!Hub_Backup::confirmed(), 'Reconnecting does not inherit central ownership');
    update_option(Hub_Backup::CONFIRMED, time());
    $worker->responses = [['enabled' => false, 'command' => null]];
    $worker->run();
    \check(!Hub_Backup::confirmed(), 'A disabled central backup schedule permits local scheduling again');

    $GLOBALS['options']=[];
    $worker=new TestWorker();
    $worker->responses=[$command,[],['offset'=>0],new \RuntimeException('timeout',503)];
    $worker->run();
    $state=Hub_Backup::state();
    \check(is_file($state['archive']) && !Hub_Backup::confirmed(),'Interrupted upload retains archive and does not take over local backups');
    $state['retry_at']=0; update_option(Hub_Backup::STATE,$state);
    $worker->responses=[['status'=>'uploading'],['enabled'=>true,'command'=>['id'=>$id,'status'=>'uploading','transport'=>'dropbox-direct-v1']],['offset'=>7],new \RuntimeException('lost finish response',503)];
    $worker->run();
    \check($worker->builds===1 && is_file(Hub_Backup::state()['archive']),'Restart uses the same archive and confirmed server offset');
    $state=Hub_Backup::state(); $state['retry_at']=0; update_option(Hub_Backup::STATE,$state);
    $worker->responses=[['status'=>'completed']]; $worker->run();
    \check(Hub_Backup::confirmed() && !is_file($state['archive']),'Reconciles lost completion response without reupload');

    $GLOBALS['options']=[];
    update_option(Hub_Backup::STATE,['id'=>$id,'status'=>'building']);
    $worker=new TestWorker(); $worker->responses=[['status'=>'building'],$command,[]]; $worker->run();
    \check($worker->builds===0 && Hub_Backup::state()['status']==='failed','Interrupted build is failed, never silently rebuilt under the same ID');
    \check(json_decode($worker->calls[2][2],true)['error_code']==='archive_missing','Reports sanitized failure code');

    $GLOBALS['options']=[];
    $worker=new TestWorker(); $worker->responses=[['enabled'=>false,'command'=>null]]; $worker->run();
    \check($worker->builds===0 && !Hub_Backup::confirmed(),'Unavailable central storage never starts an archive');

    $GLOBALS['options']=[];
    $worker=new TestWorker(); $worker->responses=[new \RuntimeException('forbidden',403)]; $worker->run();
    \check($worker->builds===0 && Hub_Backup::state()['retry_at']>time(),'Rejected authentication stops processing with backoff');

    $GLOBALS['options'] = [];
    $worker = new TestWorker();
    $worker->responses = [['enabled' => true, 'command' => ['id' => $id, 'status' => 'queued']]];
    $worker->run();
    \check($worker->builds === 0 && !$worker->uploads, 'Legacy commands never start an upload');

    $worker->responses = [$command, [], ['offset' => 0], ['upload_url' => 'https://content.dropboxapi.com.example.test/apitul/1/test']];
    $worker->run();
    \check(!$worker->uploads && is_file(Hub_Backup::state()['archive']), 'A non-Dropbox URL never receives archive bytes');
}
