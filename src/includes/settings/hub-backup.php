<?php

namespace Tempel;

/** Central backup worker. Only Hub decides when an archive is committed. */
class Hub_Backup
{
    public const STATE = 'tempel_hub_backup_state';
    public const CONFIRMED = 'tempel_hub_backup_confirmed';
    public const HOOK = 'tempel_hub_backup_poll';
    public const STEP = 'tempel_hub_backup_step';
    public const CHUNK_BYTES = 4194304;
    public const PART_BYTES = 16777216;
    private const TRANSPORT = 'dropbox-direct-v1';
    private const PREFIX = '/api/tempel/v1/backups';

    public function __construct()
    {
        add_filter('cron_schedules', array($this, 'schedules'));
        add_action(self::HOOK, array($this, 'run'));
        add_action(self::STEP, array($this, 'run'));
        add_action('admin_post_tempel_hub_backup_poll', array($this, 'manual'));
        add_action('tempel_hub_connection_changed', array($this, 'release_ownership'));
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + 30, 'tempel_hub_five_minutes', self::HOOK);
        }
    }

    public function schedules(array $schedules): array
    {
        $schedules['tempel_hub_five_minutes'] = array('interval' => 300, 'display' => 'Tempel Hub: elke vijf minuten');
        return $schedules;
    }

    public static function confirmed(): bool
    {
        return (bool) get_option(self::CONFIRMED, false) && Hub_Client::is_connected();
    }

    public static function state(): array
    {
        $state = get_option(self::STATE, array());
        return is_array($state) ? $state : array();
    }

    public function manual(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Geen toegang.');
        }
        check_admin_referer('tempel_hub_backup_poll');
        $queued = wp_next_scheduled(self::STEP) || wp_schedule_single_event(time() + 1, self::STEP);
        wp_safe_redirect(add_query_arg('tempel_hub_backup_queued', $queued ? '1' : '0', admin_url('admin.php?page=tempel-backup-settings')));
        exit;
    }

    protected function request(string $method, string $path, string $body = ''): array
    {
        $response = Hub_Client::backup_request($method, self::PREFIX . $path, $body);
        if (is_wp_error($response)) {
            throw new \RuntimeException('Hub tijdelijk niet bereikbaar. Het archief blijft bewaard.', 503);
        }
        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            $retry = max(60, min(3600, (int) wp_remote_retrieve_header($response, 'retry-after')));
            $state = self::state();
            $state['retry_after'] = $retry;
            update_option(self::STATE, $state, false);
            throw new \RuntimeException('Hub-antwoord ' . $code . '. Het archief blijft bewaard.', $code);
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) {
            throw new \RuntimeException('Ongeldig Hub-antwoord. Het archief blijft bewaard.', 503);
        }
        return $data;
    }

    public function run(): void
    {
        if (!Hub_Client::is_connected() || is_multisite()) {
            return;
        }
        $state = self::state();
        if (($state['retry_at'] ?? 0) > time()) {
            return;
        }
        $base = $this->private_base();
        $lock = fopen($base . '/worker.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) { fclose($lock); }
            return;
        }
        try {
            $this->step();
        } catch (\Throwable $error) {
            $state = self::state();
            $attempt = min(6, (int) ($state['attempts'] ?? 0) + 1);
            $delay = max((int) ($state['retry_after'] ?? 60), min(900, 30 * (2 ** $attempt))) + random_int(0, 15);
            $state['attempts'] = $attempt;
            $state['retry_at'] = time() + $delay;
            $state['message'] = 'Back-up wacht op herstel; HTTP/status ' . (int) $error->getCode() . '. Het archief blijft bewaard.';
            $state['updated_at'] = time();
            update_option(self::STATE, $state, false);
            $this->schedule($delay);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function step(): void
    {
        $state = self::state();
        // Reconcile completion even when the response to finish was lost.
        if (!empty($state['id']) && !in_array($state['status'] ?? '', array('completed', 'failed', 'cancelled', 'expired'), true)) {
            try {
                $remote = $this->request('GET', '/' . $state['id']);
            } catch (\RuntimeException $error) {
                if ($error->getCode() !== 404) { throw $error; }
                $remote = array('status' => 'expired');
            }
            if (($remote['status'] ?? '') === 'completed') {
                $this->complete($state);
                return;
            }
            if (in_array($remote['status'] ?? '', array('failed', 'cancelled', 'expired'), true)) {
                $state['status'] = $remote['status'];
                $state['message'] = 'Hub-opdracht ' . $remote['status'] . '. Lokaal archief blijft bewaard.';
                update_option(self::STATE, $state, false);
            }
        }
        $poll = $this->request('POST', '/poll', '{"version":1,"transport":"dropbox-direct-v1"}');
        if (($poll['enabled'] ?? null) === false) {
            $this->release_ownership();
            return;
        }
        $command = $poll['command'] ?? null;
        if (($poll['enabled'] ?? null) !== true || !is_array($command)) {
            return;
        }
        if (($command['transport'] ?? '') !== self::TRANSPORT) {
            return;
        }
        $id = $command['id'] ?? '';
        if (!is_string($id) || !preg_match('/^[a-f0-9-]{36}$/D', $id)) {
            throw new \RuntimeException('Ongeldige opdracht.', 422);
        }
        if (($state['id'] ?? '') !== $id) {
            $state = array('id' => $id, 'status' => 'queued', 'updated_at' => time());
            update_option(self::STATE, $state, false);
        }
        if (empty($state['archive'])) {
            // Never rebuild an interrupted archive for an already started command.
            if (($state['status'] ?? '') === 'building' || ($command['status'] ?? '') === 'uploading') {
                $this->fail($state, 'archive_missing');
                return;
            }
            if (get_transient('tempel_dropbox_backup_lock')) {
                $this->schedule(300);
                return;
            }
            $this->request('POST', '/' . $id . '/status', '{"status":"building","progress":5}');
            $state['status'] = 'building';
            $state['message'] = 'Sitepakket wordt gemaakt.';
            update_option(self::STATE, $state, false);
            try {
                $archive = $this->build($id);
                $size = filesize($archive);
                if (!$size || $size > 53687091200) { throw new \RuntimeException('Archief te groot.'); }
                $state['archive'] = $archive;
                $state['size'] = $size;
                $state['content_hash'] = self::content_hash($archive);
                $state['status'] = 'uploading';
                update_option(self::STATE, $state, false);
            } catch (\Throwable $error) {
                $this->fail($state, 'archive_failed');
                return;
            }
        }
        if (!$this->valid_archive($state)) {
            $this->fail($state, 'archive_missing');
            return;
        }
        $remote = $this->request('POST', '/' . $id . '/upload', (string) wp_json_encode(array('size' => $state['size'], 'content_hash' => $state['content_hash'], 'transport' => self::TRANSPORT, 'part_bytes' => self::PART_BYTES)));
        if (($remote['status'] ?? '') === 'completed') { $this->complete($state); return; }
        $offset = $remote['offset'] ?? null;
        if (!is_int($offset) || $offset < 0 || $offset > $state['size'] || ($offset !== $state['size'] && $offset % self::PART_BYTES !== 0)) {
            throw new \RuntimeException('Ongeldige offset.', 409);
        }
        $handle = fopen($state['archive'], 'rb');
        if (!$handle) { throw new \RuntimeException('Archief niet leesbaar.', 422); }
        $start = microtime(true);
        try {
            for ($part = 0; $part < 2 && $offset < $state['size'] && microtime(true) - $start < 25; $part++) {
                if (fseek($handle, $offset) !== 0) { throw new \RuntimeException('Leesfout.', 422); }
                $length = min(self::PART_BYTES, $state['size'] - $offset);
                $bytes = fread($handle, $length);
                if (!is_string($bytes) || strlen($bytes) !== $length) { throw new \RuntimeException('Onvolledig archief.', 422); }
                $result = $this->send_part($id, $offset, $bytes);
                if (($result['offset'] ?? null) !== $offset + $length) { throw new \RuntimeException('Onzekere upload-offset.', 409); }
                $offset = $result['offset'];
                $state['offset'] = $offset;
                $state['message'] = 'Upload: ' . (int) floor($offset * 100 / $state['size']) . '%';
                $state['updated_at'] = time();
                $state['attempts'] = 0;
                $state['retry_at'] = 0;
                update_option(self::STATE, $state, false);
            }
        } finally {
            fclose($handle);
        }
        if ($offset === $state['size']) {
            $result = $this->request('POST', '/' . $id . '/finish', '{}');
            if (($result['status'] ?? '') !== 'completed') { throw new \RuntimeException('Bevestiging ontbreekt.', 503); }
            $this->complete($state);
        } else {
            $this->schedule(10);
        }
    }

    private function send_part(string $id, int $offset, string $bytes): array
    {
        $hash = hash_init('sha256');
        $length = strlen($bytes);
        for ($position = 0; $position < $length; $position += self::CHUNK_BYTES) {
            hash_update($hash, hash('sha256', substr($bytes, $position, self::CHUNK_BYTES), true));
        }
        $content_hash = hash_final($hash);
        $path = '/' . $id . '/parts/' . $offset;
        $part = $this->request('POST', $path, (string) wp_json_encode(array('size' => $length, 'content_hash' => $content_hash)));
        if (($part['offset'] ?? null) === $offset + $length) {
            return $part;
        }
        $url = $part['upload_url'] ?? '';
        if (!is_string($url) || !preg_match('~^https://content[.]dropboxapi[.]com/apitul/1/[A-Za-z0-9_-]+$~D', $url)) {
            throw new \RuntimeException('Ongeldige Dropbox-uploadlink.', 422);
        }

        $response = $this->upload_to_dropbox($url, $bytes);
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            if (($body['content-hash'] ?? '') !== $content_hash) {
                throw new \RuntimeException('Dropbox-hash komt niet overeen.', 409);
            }
        }
        // Verify even when the Dropbox response was lost. Hub owns the offset.
        return $this->request('POST', $path . '/verify', '{}');
    }

    protected function upload_to_dropbox(string $url, string $bytes)
    {
        return wp_safe_remote_post($url, array(
            'timeout' => 25,
            'redirection' => 0,
            'headers' => array('Content-Type' => 'application/octet-stream'),
            'body' => $bytes,
        ));
    }

    private function fail(array $state, string $code): void
    {
        $this->request('POST', '/' . $state['id'] . '/status', (string) wp_json_encode(array('status' => 'failed', 'error_code' => $code)));
        $state['status'] = 'failed';
        $state['message'] = 'Back-up mislukt: ' . $code . '. Bestaande back-ups blijven behouden.';
        update_option(self::STATE, $state, false);
    }

    private function complete(array $state): void
    {
        update_option(self::CONFIRMED, time(), false);
        if ($this->valid_archive($state)) { unlink($state['archive']); }
        unset($state['archive']);
        $state['status'] = 'completed';
        $state['message'] = 'Centrale back-up door Hub bevestigd.';
        $state['updated_at'] = time();
        $state['retry_at'] = 0;
        update_option(self::STATE, $state, false);
        wp_clear_scheduled_hook(Dropbox_Backup::CRON_HOOK);
        wp_clear_scheduled_hook(Dropbox_Backup::SINGLE_HOOK);
    }

    public function release_ownership(): void
    {
        if (get_option(self::CONFIRMED, false)) {
            update_option(self::CONFIRMED, false, false);
        }
    }

    private function schedule(int $delay): void
    {
        if (!wp_next_scheduled(self::STEP)) { wp_schedule_single_event(time() + $delay, self::STEP); }
    }

    protected function private_base(): string
    {
        $temp = realpath(sys_get_temp_dir());
        if (!$temp || !is_writable($temp)) { throw new \RuntimeException('Geen privéwerkmap.'); }
        foreach (array(ABSPATH, WP_CONTENT_DIR, $_SERVER['DOCUMENT_ROOT'] ?? ABSPATH) as $public) {
            $real = realpath($public);
            if ($real && ($temp === $real || str_starts_with($temp . '/', rtrim($real, '/') . '/'))) {
                throw new \RuntimeException('Tijdelijke opslag mag niet publiek zijn.');
            }
        }
        $base = $temp . '/tempel-hub-backup-' . hash('sha256', ABSPATH);
        if (is_link($base) || (!is_dir($base) && !mkdir($base, 0700))) { throw new \RuntimeException('Kan werkmap niet maken.'); }
        chmod($base, 0700);
        return $base;
    }

    private function valid_archive(array $state): bool
    {
        if (empty($state['archive']) || empty($state['id'])) { return false; }
        $expected = $this->private_base() . '/' . $state['id'] . '.zip';
        return $state['archive'] === $expected && !is_link($expected) && is_file($expected) && filesize($expected) === ($state['size'] ?? 0);
    }

    protected function build(string $id): string
    {
        require_once TEMPEL_SETTINGS_DIR . 'src/includes/stager/class-stager-values.php';
        require_once TEMPEL_SETTINGS_DIR . 'src/includes/stager/class-stager-migration.php';
        $migration = new \Tempel_Stager_Migration();
        try {
            @set_time_limit(0);
            $migration->check();
            $package = $migration->export();
            $destination = $this->private_base() . '/' . $id . '.zip';
            if (!rename($package, $destination)) { throw new \RuntimeException('Kan archief niet bewaren.'); }
            chmod($destination, 0600);
            return $destination;
        } finally {
            $migration->cleanup();
        }
    }

    public static function content_hash(string $path): string
    {
        $handle = fopen($path, 'rb');
        if (!$handle) { throw new \RuntimeException('Archief niet leesbaar.'); }
        $context = hash_init('sha256');
        try {
            while (!feof($handle)) {
                $bytes = fread($handle, self::CHUNK_BYTES);
                if ($bytes === false) { throw new \RuntimeException('Archief niet leesbaar.'); }
                if ($bytes !== '') { hash_update($context, hash('sha256', $bytes, true)); }
            }
        } finally {
            fclose($handle);
        }
        return hash_final($context);
    }
}
