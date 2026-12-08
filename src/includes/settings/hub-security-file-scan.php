<?php

namespace Tempel;

final class Hub_Security_File_Scan
{
    private const STATE = 'tempel_hub_security_file_job';
    private const RESULT = 'tempel_hub_security_file_result';
    private const REVISION = 'tempel_hub_security_core_revision';
    private const MAX_FINDINGS = 200;
    private const MAX_ENTRIES = 100000;
    private const MAX_FILE_BYTES = 16 * 1024 * 1024;

    public static function invalidate(): void
    {
        update_option(self::REVISION, wp_generate_uuid4(), false);
    }

    private static function identity(): array
    {
        require ABSPATH . WPINC . '/version.php';
        return array($wp_version, $wp_local_package ?? 'en_US', get_option(self::REVISION, ''));
    }

    public static function due(): bool
    {
        $result = get_option(self::RESULT, array());
        $interval = !empty($result['files']['complete']) ? DAY_IN_SECONDS : HOUR_IN_SECONDS;
        return ($result['identity'] ?? null) !== self::identity() || ($result['time'] ?? 0) <= time() - $interval;
    }

    public static function snapshot(int $now, int $max_findings): ?array
    {
        $result = get_option(self::RESULT, array());
        if (($result['identity'] ?? null) !== self::identity() || ($result['time'] ?? 0) <= $now - 2 * DAY_IN_SECONDS
            || $result['time'] > $now) return null;
        $files = $result['files'];
        $limit = max(0, min(self::MAX_FINDINGS, $max_findings));
        if (count($files['findings']) > $limit) {
            $files['findings'] = array_slice($files['findings'], 0, $limit);
            $files['complete'] = false;
        }
        return $files;
    }

    public static function step(): bool
    {
        $identity = self::identity();
        $job = get_option(self::STATE, array());
        if (self::updating()) {
            if ($job) self::finish($job, false);
            return false;
        }
        if (!$job) {
            if (!self::due()) return false;
            $job = self::start($identity);
        }
        if ($job['identity'] !== $identity || $job['started'] <= time() - 3 * HOUR_IN_SECONDS) {
            self::finish($job, false);
            return false;
        }

        $root = realpath(ABSPATH);
        if ($root === false) {
            self::finish($job, false);
            return false;
        }
        // Limit work by entries and elapsed time. The checksum map and cursor survive cron requests.
        $deadline = microtime(true) + 1.0;
        for ($count = 0; $count < 150 && microtime(true) < $deadline; ++$count) {
            if ($job['entries'] >= self::MAX_ENTRIES || $job['overflow']) {
                self::finish($job, false);
                return false;
            }
            if ($job['index'] < count($job['checksums'])) {
                [$path, $checksum] = $job['checksums'][$job['index']++];
                self::check_core($root, $path, $checksum, $job);
            } elseif ($job['dirs']) {
                self::check_upload($root, $job);
            } else {
                self::finish($job, $job['complete'] && !self::updating() && $identity === self::identity());
                return false;
            }
            ++$job['entries'];
        }
        update_option(self::STATE, $job, false);
        return true;
    }

    private static function updating(): bool
    {
        return wp_is_maintenance_mode()
            || (int) get_option('core_updater.lock', 0) > time() - 15 * MINUTE_IN_SECONDS;
    }

    private static function start(array $identity): array
    {
        $query = add_query_arg(array('version' => $identity[0], 'locale' => $identity[1]), 'https://api.wordpress.org/core/checksums/1.0/');
        $response = wp_safe_remote_get($query, array('timeout' => 8, 'redirection' => 0, 'limit_response_size' => 2 * 1024 * 1024));
        $payload = !is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200
            ? json_decode(wp_remote_retrieve_body($response), true) : null;
        $map = $payload['checksums'] ?? null;
        $checksums = array();
        $complete = is_array($map) && isset($map['wp-includes/version.php'], $map['wp-admin/admin.php']);
        if ($complete) {
            foreach ($map as $path => $hash) {
                if (is_string($path) && str_starts_with($path, 'wp-content/')) continue;
                if (!self::valid_path($path) || !is_string($hash) || !preg_match('/^[a-f0-9]{32}$/D', $hash)) {
                    $complete = false;
                    continue;
                }
                $checksums[] = array($path, $hash);
            }
        }

        $root = realpath(ABSPATH);
        $uploads = wp_get_upload_dir();
        $base = untrailingslashit((string) ($uploads['basedir'] ?? ''));
        $real = $base !== '' ? realpath($base) : false;
        $dirs = array();
        if (!empty($uploads['error']) || !$root || !$base) {
            $complete = false;
        } elseif ($real && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            $path = substr($real, strlen($root) + 1);
            if (self::valid_path($path) && !is_link($base) && is_dir($real)) {
                $dirs[] = array('path' => $path, 'index' => 0);
            } else {
                $complete = false;
            }
        } elseif ($real || !str_starts_with($base, $root . DIRECTORY_SEPARATOR)
            || !self::valid_path(substr($base, strlen($root) + 1)) || !is_dir(dirname($base)) || !is_readable(dirname($base))) {
            $complete = false;
        }

        return array(
            'identity' => $identity, 'started' => time(), 'complete' => $complete, 'overflow' => false,
            'entries' => 0, 'index' => 0, 'checksums' => $checksums, 'dirs' => $dirs, 'findings' => array(),
        );
    }

    private static function valid_path($path): bool
    {
        return is_string($path) && strlen($path) <= 300
            && preg_match('~^(?!/)(?!.*(?:^|/)\.\.(?:/|$))[a-zA-Z0-9_./ -]+$~D', $path) === 1;
    }

    private static function check_core(string $root, string $path, string $expected, array &$job): void
    {
        $file = $root . '/' . $path;
        $real = realpath($file);
        if ($real === false && !is_link($file)) {
            // Search up to the nearest existing parent to tell an absent tree from an unreadable one.
            $parent = dirname($file);
            while ($parent !== $root && !file_exists($parent) && !is_link($parent)) $parent = dirname($parent);
            $parent_real = realpath($parent);
            if (!$parent_real || ($parent_real !== $root && !str_starts_with($parent_real, $root . '/'))
                || !is_dir($parent) || !is_readable($parent) || !is_executable($parent)) {
                $job['complete'] = false;
            } else {
                self::finding($job, $path, 'core_missing', 'missing');
            }
            return;
        }
        if (!$real || !str_starts_with($real, $root . '/') || !self::readable_file($real)) {
            $job['complete'] = false;
            return;
        }

        $actual = @md5_file($real);
        if ($actual === false) $job['complete'] = false;
        elseif (!hash_equals($expected, $actual)) self::hash_finding($job, $path, 'core_modified', $real);
    }

    private static function check_upload(string $root, array &$job): void
    {
        $offset = array_key_last($job['dirs']);
        $cursor =& $job['dirs'][$offset];
        $directory = $root . '/' . $cursor['path'];
        $real = realpath($directory);
        if ($real !== $directory || !is_readable($directory)) {
            $job['complete'] = false;
            array_pop($job['dirs']);
            return;
        }
        try {
            $mtime = filemtime($directory);
            if ($mtime === false || (isset($cursor['mtime']) && $cursor['mtime'] !== $mtime)) {
                throw new \RuntimeException('Directory changed during the scan');
            }
            $cursor['mtime'] = $mtime;

            static $iterator = null;
            static $iterator_path = '';
            if ($iterator_path !== $directory || !$iterator || $iterator->key() !== $cursor['index']) {
                $iterator = new \DirectoryIterator($directory);
                $iterator_path = $directory;
                $iterator->seek($cursor['index']);
            }
            if (!$iterator->valid()) {
                array_pop($job['dirs']);
                return;
            }

            $entry = $iterator->getFileInfo();
            $name = $entry->getFilename();
            $path = $cursor['path'] . '/' . $name;
            $iterator->next();
            ++$cursor['index'];
            if (!$iterator->valid()) array_pop($job['dirs']);
            if ($name === '.' || $name === '..') return;
            if (!self::valid_path($path) || $entry->isLink()) {
                $job['complete'] = false;
            } elseif ($entry->isDir()) {
                $job['dirs'][] = array('path' => $path, 'index' => 0);
            } elseif (preg_match('/\.(?:php\d*|phtml|pht|phar)(?:\.|$)/i', $entry->getFilename())) {
                if ($entry->getFilename() === 'index.php' && self::protective_index($entry->getPathname())) return;
                self::hash_finding($job, $path, 'php_in_uploads', $entry->getPathname());
            } elseif (preg_match('/\.(?:cgi|pl|py|sh|exe|dll|so|asp|aspx|jsp)$/iD', $entry->getFilename())
                || ($entry->isFile() && ($entry->getPerms() & 0111) && self::has_executable_signature($entry->getPathname()))) {
                self::hash_finding($job, $path, 'unexpected_executable', $entry->getPathname());
            }
        } catch (\Throwable $error) {
            $job['complete'] = false;
            if (isset($job['dirs'][$offset])) array_pop($job['dirs']);
        }
    }

    private static function protective_index(string $file): bool
    {
        if (!self::readable_file($file) || filesize($file) > 256) return false;
        $contents = @file_get_contents($file, false, null, 0, 257);
        return is_string($contents) && (trim($contents) === ''
            || preg_match('~^\s*<\?php\s*(?://\s*Silence is golden\.?\s*)?(?:\?>\s*)?$~iD', $contents) === 1);
    }

    private static function has_executable_signature(string $file): bool
    {
        $prefix = @file_get_contents($file, false, null, 0, 4);
        return is_string($prefix) && (str_starts_with($prefix, '#!') || str_starts_with($prefix, "\x7fELF") || str_starts_with($prefix, 'MZ'));
    }

    private static function readable_file(string $file): bool
    {
        $size = @filesize($file);
        return is_file($file) && is_readable($file) && $size !== false && $size <= self::MAX_FILE_BYTES;
    }

    private static function hash_finding(array &$job, string $path, string $kind, string $file): void
    {
        $hash = self::readable_file($file) ? @hash_file('sha256', $file) : false;
        if ($hash === false) $job['complete'] = false;
        else self::finding($job, $path, $kind, $hash);
    }

    private static function finding(array &$job, string $path, string $kind, string $hash): void
    {
        if (count($job['findings']) >= self::MAX_FINDINGS) {
            $job['overflow'] = true;
            return;
        }
        $job['findings'][] = array('path' => $path, 'kind' => $kind, 'sha256' => $hash);
    }

    private static function finish(array $job, bool $complete): void
    {
        $now = time();
        update_option(self::RESULT, array(
            'identity' => $job['identity'],
            'time' => $now,
            'files' => array('checked_at' => gmdate('c', $now), 'complete' => $complete, 'findings' => $job['findings']),
        ), false);
        delete_option(self::STATE);
    }
}
