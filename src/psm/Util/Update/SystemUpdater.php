<?php

/**
 * PHP Server Monitor — GitHub release checker, SHA-256 verifier, self-updater,
 * and admin notification service.
 *
 * Based on PHP Server Monitor (GPL-3.0-or-later).
 */

namespace psm\Util\Update;

use psm\Service\Database;
use psm\Util\Install\Installer;
use psm\Util\Notify\EmailRenderer;
use psm\Util\Notify\TargetManager;

class SystemUpdater
{
    /** @var Database */
    protected $db;

    /** @var string Absolute path to installation root (no trailing slash) */
    protected $rootDir;

    /** @var string[] Strictly allowlisted HTTPS hosts for GitHub API & release assets */
    protected static $allowedHosts = array(
        'api.github.com',
        'github.com',
        'objects.githubusercontent.com',
        'release-assets.githubusercontent.com',
        'codeload.github.com',
    );

    /** @var string[] Subtrees eligible for stale-file pruning from manifest */
    protected static $managedPrefixes = array('src/', 'vendor/', 'cron/', 'docs/');

    public function __construct(Database $db, ?string $rootDir = null)
    {
        $this->db = $db;
        $this->rootDir = rtrim($rootDir !== null ? $rootDir : realpath(PSM_PATH_SRC . '..'), '/\\');
        (new Installer($db))->ensureSchema410();
    }

    /**
     * Check filesystem and PHP extension prerequisites for in-place self-updates.
     *
     * @return array{ok: bool, checks: array<int, array{key: string, label: string, ok: bool, detail: string}>}
     */
    public function preflight(): array
    {
        $backupDir = $this->backupDir();
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0755, true);
        }
        $this->ensureLogsProtected();

        $checks = array(
            array(
                'key' => 'curl',
                'label' => 'cURL extension',
                'ok' => function_exists('curl_init'),
                'detail' => function_exists('curl_init') ? 'Available' : 'Required to download releases from GitHub',
            ),
            array(
                'key' => 'archive',
                'label' => 'Archive support (ZipArchive / PharData)',
                'ok' => class_exists('\ZipArchive') || class_exists('\PharData'),
                'detail' => class_exists('\ZipArchive')
                    ? 'ZipArchive available'
                    : (class_exists('\PharData') ? 'PharData available (.tar.gz)' : 'Enable php-zip or phar extension'),
            ),
            array(
                'key' => 'root_writable',
                'label' => 'Webroot writable',
                'ok' => is_writable($this->rootDir),
                'detail' => is_writable($this->rootDir) ? 'Writable' : 'Directory is not writable by PHP',
            ),
            array(
                'key' => 'src_writable',
                'label' => 'Application directory (src/) writable',
                'ok' => is_dir($this->rootDir . '/src') && is_writable($this->rootDir . '/src'),
                'detail' => (is_dir($this->rootDir . '/src') && is_writable($this->rootDir . '/src')) ? 'Writable' : 'src/ is not writable by PHP',
            ),
            array(
                'key' => 'vendor_writable',
                'label' => 'Dependencies (vendor/) writable',
                'ok' => is_dir($this->rootDir . '/vendor') && is_writable($this->rootDir . '/vendor'),
                'detail' => (is_dir($this->rootDir . '/vendor') && is_writable($this->rootDir . '/vendor')) ? 'Writable' : 'vendor/ is not writable by PHP',
            ),
            array(
                'key' => 'backup_writable',
                'label' => 'Backup directory (logs/backups/) writable',
                'ok' => is_dir($backupDir) && is_writable($backupDir),
                'detail' => (is_dir($backupDir) && is_writable($backupDir)) ? 'Writable' : 'Cannot write rollback backups',
            ),
        );

        $ok = true;
        foreach ($checks as $c) {
            if (!$c['ok']) {
                $ok = false;
                break;
            }
        }
        return array('ok' => $ok, 'checks' => $checks);
    }

    /**
     * Check GitHub Releases API for the latest release (cached unless $force is true).
     *
     * @param bool $force Bypass cache interval
     * @return array
     */
    public function checkForUpdates(bool $force = false): array
    {
        $lastCheck = (int) psm_get_conf('last_update_check', 0);
        $cachedRaw = (string) psm_get_conf('update_release_cache', '');
        $cached = $cachedRaw !== '' ? json_decode($cachedRaw, true) : null;

        if (!$force && is_array($cached) && (time() - $lastCheck) < PSM_UPDATE_INTERVAL && !empty($cached['version'])) {
            return $this->hydrateReleaseInfo($cached, true);
        }

        $res = $this->httpGet(PSM_UPDATE_URL, array(
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ), 15);

        if (!$res['ok']) {
            if (is_array($cached) && !empty($cached['version'])) {
                $info = $this->hydrateReleaseInfo($cached, true);
                $info['error'] = $res['error'];
                return $info;
            }
            return array(
                'ok' => false,
                'error' => $res['error'],
                'current_version' => PSM_VERSION,
                'version' => '',
                'update_available' => false,
                'is_major_upgrade' => false,
                'checked_at' => $lastCheck,
            );
        }

        $parsed = $this->parseReleasePayload((string) $res['body']);
        if (!$parsed['ok']) {
            return $parsed;
        }

        psm_update_conf('last_update_check', (string) time());
        psm_update_conf('version_update_check', $parsed['version']);
        psm_update_conf('update_release_cache', json_encode($parsed, JSON_UNESCAPED_SLASHES));

        return $this->hydrateReleaseInfo($parsed, false);
    }

    /**
     * Pure parser for GitHub release JSON payload (testable offline).
     *
     * @param string $jsonBody
     * @return array
     */
    public function parseReleasePayload(string $jsonBody): array
    {
        $data = json_decode($jsonBody, true);
        if (!is_array($data) || empty($data['tag_name'])) {
            return array(
                'ok' => false,
                'error' => 'Invalid release metadata returned by GitHub.',
                'current_version' => PSM_VERSION,
                'version' => '',
                'update_available' => false,
                'is_major_upgrade' => false,
            );
        }

        $tag = (string) $data['tag_name'];
        $version = ltrim($tag, 'vV');
        if ($version === '' || strlen($version) > 32 || !preg_match('/^\d+\.\d+(?:\.\d+)?(?:-[a-zA-Z0-9.]+)?$/', $version)) {
            return array(
                'ok' => false,
                'error' => 'Unexpected release version format: ' . $tag,
                'current_version' => PSM_VERSION,
                'version' => '',
                'update_available' => false,
                'is_major_upgrade' => false,
            );
        }

        $zipUrl = '';
        $zipName = '';
        $zipDigest = '';
        $tarUrl = '';
        $tarName = '';
        $tarDigest = '';
        $sha256Url = '';

        foreach ((array) ($data['assets'] ?? array()) as $asset) {
            if (!is_array($asset) || empty($asset['name']) || empty($asset['browser_download_url'])) {
                continue;
            }
            $name = (string) $asset['name'];
            $url = (string) $asset['browser_download_url'];
            $digest = (string) ($asset['digest'] ?? '');
            if (stripos($digest, 'sha256:') === 0) {
                $digest = strtolower(substr($digest, 7));
            } else {
                $digest = '';
            }

            if ($name === 'SHA256SUMS.txt') {
                $sha256Url = $url;
            } elseif (preg_match('/^phpservermon-.*\.zip$/i', $name)) {
                $zipUrl = $url;
                $zipName = $name;
                $zipDigest = $digest;
            } elseif (preg_match('/^phpservermon-.*\.tar\.gz$/i', $name)) {
                $tarUrl = $url;
                $tarName = $name;
                $tarDigest = $digest;
            }
        }

        $body = (string) ($data['body'] ?? '');
        if (mb_strlen($body) > 4000) {
            $body = mb_substr($body, 0, 4000) . "\n...";
        }

        return array(
            'ok' => true,
            'tag_name' => $tag,
            'version' => $version,
            'name' => (string) ($data['name'] ?? $tag),
            'body' => $body,
            'html_url' => (string) ($data['html_url'] ?? ''),
            'published_at' => (string) ($data['published_at'] ?? ''),
            'zip_url' => $zipUrl,
            'zip_name' => $zipName,
            'zip_digest' => $zipDigest,
            'tar_url' => $tarUrl,
            'tar_name' => $tarName,
            'tar_digest' => $tarDigest,
            'sha256_url' => $sha256Url,
            'checked_at' => time(),
        );
    }

    /**
     * Enrich parsed release data with live version comparison flags.
     */
    protected function hydrateReleaseInfo(array $parsed, bool $fromCache): array
    {
        $version = (string) ($parsed['version'] ?? '');
        $parsed['ok'] = true;
        $parsed['from_cache'] = $fromCache;
        $parsed['current_version'] = PSM_VERSION;
        $parsed['update_available'] = $version !== '' && version_compare($version, PSM_VERSION, '>');
        $parsed['is_major_upgrade'] = $version !== '' && self::isMajorUpgrade(PSM_VERSION, $version);
        $parsed['has_package'] = !empty($parsed['zip_url']) || !empty($parsed['tar_url']);
        $parsed['error'] = '';
        return $parsed;
    }

    /**
     * Determine whether upgrading from $current to $target crosses a major semver boundary.
     */
    public static function isMajorUpgrade(string $current, string $target): bool
    {
        $curMajor = (int) explode('.', ltrim($current, 'vV'))[0];
        $tgtMajor = (int) explode('.', ltrim($target, 'vV'))[0];
        return $tgtMajor > $curMajor;
    }

    /**
     * Download, verify SHA-256, back up, extract, apply, and migrate the latest GitHub release.
     *
     * @param string $trigger 'manual' | 'cron'
     * @return array{ok: bool, error?: string, version?: string, backup?: string}
     */
    public function installLatestRelease(string $trigger = 'manual'): array
    {
        $pf = $this->preflight();
        if (!$pf['ok']) {
            return $this->recordFailure($trigger, '', 'Pre-flight checks failed. Fix directory or PHP extension issues before updating.');
        }

        $lockTime = (int) psm_get_conf('update_lock_time', 0);
        if ($lockTime > 0 && (time() - $lockTime) < 300) {
            return array('ok' => false, 'error' => 'An update is already in progress. Please wait a few minutes.');
        }
        psm_update_conf('update_lock_time', (string) time());

        $tempArchive = '';
        $stageDir = '';
        try {
            $info = $this->checkForUpdates(true);
            if (empty($info['ok'])) {
                return $this->recordFailure($trigger, '', $info['error'] ?? 'Failed to fetch release information.');
            }
            if (empty($info['update_available'])) {
                return array('ok' => false, 'error' => 'Already up to date (v' . PSM_VERSION . ').');
            }

            $useZip = class_exists('\ZipArchive') && !empty($info['zip_url']);
            $assetUrl = $useZip ? $info['zip_url'] : ($info['tar_url'] ?? '');
            $assetName = $useZip ? $info['zip_name'] : ($info['tar_name'] ?? '');
            $apiDigest = $useZip ? ($info['zip_digest'] ?? '') : ($info['tar_digest'] ?? '');

            if ($assetUrl === '' || $assetName === '') {
                return $this->recordFailure($trigger, $info['version'], 'Release does not contain a compatible deployment archive.');
            }

            $expectedSha = '';
            if (!empty($info['sha256_url'])) {
                $sumRes = $this->httpGet($info['sha256_url'], array('Accept: text/plain'), 15);
                if ($sumRes['ok']) {
                    $expectedSha = self::extractSha256FromSums((string) $sumRes['body'], $assetName);
                }
            }
            if ($expectedSha === '' && preg_match('/^[a-f0-9]{64}$/i', $apiDigest)) {
                $expectedSha = strtolower($apiDigest);
            }
            if ($expectedSha === '') {
                return $this->recordFailure($trigger, $info['version'], 'No SHA-256 checksum available for release verification.');
            }

            $ext = $useZip ? '.zip' : '.tar.gz';
            $tempBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psm_upd_' . bin2hex(random_bytes(8));
            $tempArchive = $tempBase . $ext;
            $stageDir = $tempBase . '_stage';

            $dl = $this->downloadToFile($assetUrl, $tempArchive, 120);
            if (!$dl['ok']) {
                return $this->recordFailure($trigger, $info['version'], 'Download failed: ' . $dl['error']);
            }

            return $this->applyVerifiedArchive($tempArchive, $stageDir, $expectedSha, $info['version'], $trigger, $useZip);
        } catch (\Throwable $e) {
            return $this->recordFailure($trigger, '', 'Update error: ' . $e->getMessage());
        } finally {
            if ($tempArchive !== '' && is_file($tempArchive)) {
                @unlink($tempArchive);
            }
            if ($stageDir !== '' && is_dir($stageDir)) {
                $this->removeDirectory($stageDir);
            }
            psm_update_conf('update_lock_time', '0');
        }
    }

    /**
     * Verify SHA-256 checksum of a local archive and apply it non-destructively.
     * Separated from HTTP download so offline integration tests can exercise full install/rollback.
     *
     * @return array{ok: bool, error?: string, version?: string, backup?: string, files_updated?: int}
     */
    public function applyVerifiedArchive(
        string $archivePath,
        string $stageDir,
        string $expectedSha256,
        string $targetVersion,
        string $trigger = 'manual',
        bool $isZip = true
    ): array {
        $actualSha = strtolower((string) hash_file('sha256', $archivePath));
        $expectedSha = strtolower(trim($expectedSha256));
        if (!preg_match('/^[a-f0-9]{64}$/', $expectedSha) || !hash_equals($expectedSha, $actualSha)) {
            return $this->recordFailure($trigger, $targetVersion, 'SHA-256 checksum mismatch. Update aborted for safety.');
        }

        if (!@mkdir($stageDir, 0755, true) && !is_dir($stageDir)) {
            return $this->recordFailure($trigger, $targetVersion, 'Failed to create temporary extraction directory.');
        }

        $extracted = $this->extractArchive($archivePath, $stageDir, $isZip);
        if (!$extracted['ok']) {
            return $this->recordFailure($trigger, $targetVersion, $extracted['error']);
        }

        $requiredMarkers = array(
            'index.php',
            'src/bootstrap.php',
            'vendor/autoload.php',
            'src/includes/psmconfig.inc.php',
        );
        foreach ($requiredMarkers as $marker) {
            if (!is_file($stageDir . '/' . $marker)) {
                return $this->recordFailure($trigger, $targetVersion, "Release archive missing required file: {$marker}");
            }
        }

        // Never overwrite config.php
        if (is_file($stageDir . '/config.php')) {
            @unlink($stageDir . '/config.php');
        }

        // Enumerate staged relative files safely
        $stagedFiles = $this->listRelativeFiles($stageDir);
        if (empty($stagedFiles)) {
            return $this->recordFailure($trigger, $targetVersion, 'Release archive contained no files.');
        }

        // Create rollback backup of existing files about to be overwritten
        $backupName = 'pre-update-v' . PSM_VERSION . '-' . date('Ymd-His') . '.zip';
        $backupPath = $this->createRollbackBackup($backupName, $stagedFiles);

        // Copy staged files into installation root non-destructively
        $updatedCount = 0;
        foreach ($stagedFiles as $rel) {
            if ($rel === 'config.php' || strpos($rel, '..') !== false) {
                continue;
            }
            $src = $stageDir . '/' . $rel;
            $dst = $this->rootDir . '/' . $rel;
            $dstDir = dirname($dst);
            if (!is_dir($dstDir)) {
                @mkdir($dstDir, 0755, true);
            }
            if (!@copy($src, $dst)) {
                return $this->recordFailure(
                    $trigger,
                    $targetVersion,
                    "Failed writing {$rel}. Rollback backup saved at logs/backups/{$backupName}."
                );
            }
            @chmod($dst, substr($rel, -3) === '.sh' ? 0755 : 0644);
            $updatedCount++;
        }

        // Prune stale files that belonged to the previous manifest strictly within managed subtrees
        $manifestPath = $this->rootDir . '/logs/installed-files.json';
        if (is_file($manifestPath)) {
            $oldManifest = json_decode((string) file_get_contents($manifestPath), true);
            if (is_array($oldManifest)) {
                $newSet = array_flip($stagedFiles);
                foreach ($oldManifest as $oldRel) {
                    if (!is_string($oldRel) || isset($newSet[$oldRel]) || strpos($oldRel, '..') !== false) {
                        continue;
                    }
                    $inManaged = false;
                    foreach (self::$managedPrefixes as $prefix) {
                        if (strpos($oldRel, $prefix) === 0) {
                            $inManaged = true;
                            break;
                        }
                    }
                    if ($inManaged) {
                        $oldFull = $this->rootDir . '/' . $oldRel;
                        if (is_file($oldFull)) {
                            @unlink($oldFull);
                        }
                    }
                }
            }
        }
        $this->ensureLogsProtected();
        @file_put_contents($manifestPath, json_encode($stagedFiles, JSON_UNESCAPED_SLASHES));

        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        $oldDbVersion = (string) psm_get_conf('version', PSM_VERSION);
        $installer = new Installer($this->db);
        $installer->upgrade($oldDbVersion, $targetVersion);
        psm_update_conf('version', $targetVersion);
        psm_update_conf('version_update_check', $targetVersion);
        psm_update_conf('update_last_installed_version', $targetVersion);
        psm_update_conf('update_last_result', json_encode(array(
            'ok' => true,
            'from' => PSM_VERSION,
            'version' => $targetVersion,
            'trigger' => $trigger,
            'backup' => $backupPath !== '' ? basename($backupPath) : '',
            'files_updated' => $updatedCount,
            'time' => date('Y-m-d H:i:s'),
        ), JSON_UNESCAPED_SLASHES));

        psm_add_log(
            0,
            'system',
            'Updated from <b>v' . htmlspecialchars(PSM_VERSION, ENT_QUOTES, 'UTF-8') . '</b> to <b>v'
            . htmlspecialchars($targetVersion, ENT_QUOTES, 'UTF-8') . '</b> (' . htmlspecialchars($trigger, ENT_QUOTES, 'UTF-8')
            . ', ' . $updatedCount . ' files).'
        );

        return array(
            'ok' => true,
            'version' => $targetVersion,
            'backup' => $backupPath !== '' ? basename($backupPath) : '',
            'files_updated' => $updatedCount,
        );
    }

    /**
     * Cron entry point: checks GitHub on schedule, emails admins, and optionally auto-installs minor/patch releases.
     */
    public function runCron(): void
    {
        $mode = (string) psm_get_conf('update_mode', 'notify');
        if ($mode === 'off') {
            return;
        }
        $lastCheck = (int) psm_get_conf('last_update_check', 0);
        if ((time() - $lastCheck) < PSM_UPDATE_INTERVAL) {
            return;
        }

        $info = $this->checkForUpdates(true);
        if (empty($info['ok']) || empty($info['update_available'])) {
            return;
        }

        $ver = (string) $info['version'];
        $lastNotified = (string) psm_get_conf('update_last_notified_version', '');

        if ($mode === 'notify' || !empty($info['is_major_upgrade'])) {
            if ($lastNotified !== $ver) {
                $kind = (!empty($info['is_major_upgrade']) && $mode === 'auto') ? 'major_held' : 'available';
                $this->notifyAdmins($kind, $info);
                psm_update_conf('update_last_notified_version', $ver);
            }
            return;
        }

        if ($mode === 'auto') {
            $res = $this->installLatestRelease('cron');
            if (!empty($res['ok'])) {
                $this->notifyAdmins('installed', $info, '', (string) ($res['backup'] ?? ''));
                psm_update_conf('update_last_notified_version', $ver);
            } elseif ($lastNotified !== $ver) {
                $this->notifyAdmins('failed', $info, (string) ($res['error'] ?? 'Unknown error'));
                psm_update_conf('update_last_notified_version', $ver);
            }
        }
    }

    /**
     * Send branded HTML email to admins (and optionally to active default targets).
     */
    public function notifyAdmins(string $kind, array $info, string $error = '', string $backup = ''): void
    {
        $e = static function ($s) {
            return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        };
        $siteTitle = psm_site_title();
        $ver = (string) ($info['version'] ?? '');
        $fromVer = PSM_VERSION;
        $notes = trim((string) ($info['body'] ?? ''));
        $notesHtml = $notes !== ''
            ? '<div style="margin-top:14px;padding:12px 14px;background:#f4f4f5;border:1px solid #e4e4e7;border-radius:8px;font:12px/1.5 ui-monospace,Consolas,monospace;color:#3f3f46;white-space:pre-wrap;">'
                . $e(mb_substr($notes, 0, 1200)) . '</div>'
            : '';
        $notesText = $notes !== '' ? "\n\nRelease notes:\n" . mb_substr($notes, 0, 1200) : '';

        $baseUrl = psm_dashboard_url();
        $ctaUrl = $baseUrl !== '' ? rtrim($baseUrl, '/') . '/?mod=config#config-updates' : '';
        $ctaLabel = 'Open Updates Settings';
        $accent = '#0891b2';

        switch ($kind) {
            case 'installed':
                $subject = "[{$siteTitle}] Auto-updated to v{$ver}";
                $heading = "Updated to v{$ver}";
                $bodyHtml = "<p style=\"margin:0;\">Your installation on <strong>{$e($siteTitle)}</strong> was automatically updated from <strong>v{$e($fromVer)}</strong> to <strong>v{$e($ver)}</strong>."
                    . ($backup !== '' ? " Rollback backup: <code>{$e($backup)}</code>." : '') . '</p>' . $notesHtml;
                $bodyText = "{$siteTitle} was automatically updated from v{$fromVer} to v{$ver}."
                    . ($backup !== '' ? " Rollback backup: {$backup}." : '') . $notesText;
                $accent = '#16a34a';
                $statusFlag = 'up';
                break;

            case 'major_held':
                $subject = "[{$siteTitle}] Major update v{$ver} awaiting approval";
                $heading = "Major update v{$ver} available";
                $bodyHtml = "<p style=\"margin:0;\">A new major version (<strong>v{$e($ver)}</strong>) is available (currently running <strong>v{$e($fromVer)}</strong>). "
                    . 'Auto-update paused because it crosses a major version boundary. Review the release notes and install with 1 click when ready.</p>' . $notesHtml;
                $bodyText = "Major update v{$ver} is available for {$siteTitle} (currently v{$fromVer}). Auto-update held for 1-click admin approval." . $notesText;
                $accent = '#d97706';
                $statusFlag = 'up';
                $ctaLabel = 'Review & Install Update';
                break;

            case 'failed':
                $subject = "[{$siteTitle}] Auto-update to v{$ver} failed";
                $heading = "Update to v{$ver} failed";
                $bodyHtml = "<p style=\"margin:0;\">Automatic update from <strong>v{$e($fromVer)}</strong> to <strong>v{$e($ver)}</strong> failed:</p>"
                    . '<p style="margin:10px 0 0;color:#b91c1c;font-weight:600;">' . $e($error) . '</p>';
                $bodyText = "Auto-update of {$siteTitle} from v{$fromVer} to v{$ver} failed: {$error}";
                $accent = '#dc2626';
                $statusFlag = 'down';
                break;

            case 'available':
            default:
                $subject = "[{$siteTitle}] Update v{$ver} available";
                $heading = "Version v{$ver} is available";
                $bodyHtml = "<p style=\"margin:0;\">A new release (<strong>v{$e($ver)}</strong>) is available for <strong>{$e($siteTitle)}</strong> (currently running <strong>v{$e($fromVer)}</strong>).</p>" . $notesHtml;
                $bodyText = "New release v{$ver} is available for {$siteTitle} (currently v{$fromVer})." . $notesText;
                $statusFlag = 'up';
                $ctaLabel = 'Review & Install Update';
                break;
        }

        if ($ctaUrl !== '') {
            $bodyText .= "\n\n{$ctaLabel}: {$ctaUrl}";
        }

        psm_add_log(0, 'system', '<b>' . $e($heading) . '</b>' . ($error !== '' ? ' — ' . $e($error) : ''));

        if (psm_get_conf('email_status') == '1') {
            $admins = $this->db->query(
                'SELECT `user_id`, `name`, `email` FROM `' . PSM_DB_PREFIX . 'users` WHERE `level` = ' . (int) PSM_USER_ADMIN . " AND `email` != ''"
            );
            list($renderedSubject, $html, $text) = EmailRenderer::renderSystemNotice(
                $subject,
                $heading,
                $bodyHtml,
                $bodyText,
                $ctaLabel,
                $ctaUrl,
                $accent
            );
            foreach ((array) $admins as $admin) {
                if (trim((string) $admin['email']) === '') {
                    continue;
                }
                try {
                    $mail = psm_build_mail();
                    $mail->isHTML(true);
                    $mail->Subject = $renderedSubject;
                    $mail->Body = $html;
                    $mail->AltBody = $text;
                    $mail->addAddress($admin['email'], $admin['name']);
                    $mail->send();
                } catch (\Throwable $ex) {
                    // Best-effort delivery
                }
            }
        }

        if (psm_get_conf('update_notify_targets', '0') === '1') {
            $tm = new TargetManager($this->db);
            $defaults = array_filter($tm->defaults(), static function ($t) {
                return (int) ($t['active'] ?? 0) === 1;
            });
            if (!empty($defaults)) {
                $event = array(
                    'server_id' => 0,
                    'title' => $subject,
                    'label' => $siteTitle . ' Updater',
                    'ip' => $baseUrl !== '' ? $baseUrl : 'GitHub',
                    'port' => '',
                    'type' => 'website',
                    'status' => $statusFlag,
                    'error' => $heading . ($error !== '' ? ': ' . $error : ''),
                    'down_for' => '',
                    'date' => date('Y-m-d H:i:s'),
                    'url' => $ctaUrl,
                );
                foreach ($defaults as $target) {
                    try {
                        $tm->send($target, array($event), false);
                    } catch (\Throwable $ex) {
                        // Best-effort delivery
                    }
                }
            }
        }
    }

    /**
     * List stored rollback backup archives, newest first.
     *
     * @return array<int, array{name: string, size_kb: int, date: string}>
     */
    public function listBackups(): array
    {
        $dir = $this->backupDir();
        if (!is_dir($dir)) {
            return array();
        }
        $files = glob($dir . '/pre-update-*.zip');
        if (!is_array($files)) {
            return array();
        }
        rsort($files);
        $out = array();
        foreach ($files as $f) {
            $out[] = array(
                'name' => basename($f),
                'size_kb' => (int) round(((int) filesize($f)) / 1024),
                'date' => date('Y-m-d H:i:s', (int) filemtime($f)),
            );
        }
        return $out;
    }

    /**
     * Parse SHA256SUMS.txt contents for a given filename.
     */
    public static function extractSha256FromSums(string $sumsText, string $assetName): string
    {
        foreach (preg_split('/\r?\n/', $sumsText) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^([a-f0-9]{64})\s+\*?(.+)$/i', $line, $m)) {
                if (basename(trim($m[2])) === $assetName) {
                    return strtolower($m[1]);
                }
            }
        }
        return '';
    }

    /**
     * Validate that a URL uses HTTPS and matches the strict GitHub host allowlist.
     */
    public static function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        return $scheme === 'https' && in_array($host, self::$allowedHosts, true);
    }

    protected function httpGet(string $url, array $headers = array(), int $timeout = 20): array
    {
        if (!function_exists('curl_init')) {
            return array('ok' => false, 'code' => 0, 'error' => 'cURL extension is not available.', 'body' => '');
        }
        $current = $url;
        for ($hop = 0; $hop <= 5; $hop++) {
            if (!self::isAllowedUrl($current)) {
                return array('ok' => false, 'code' => 0, 'error' => 'Blocked non-allowlisted update URL.', 'body' => '');
            }
            $respHeaders = array();
            $ch = curl_init($current);
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => array_merge(array('User-Agent: PHPServerMonitor/' . PSM_VERSION), $headers),
                CURLOPT_HEADERFUNCTION => static function ($ch, $headerLine) use (&$respHeaders) {
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($headerLine);
                },
            ));
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($body === false) {
                return array('ok' => false, 'code' => 0, 'error' => $err ?: 'Network request failed', 'body' => '');
            }
            if (in_array($code, array(301, 302, 303, 307, 308), true) && !empty($respHeaders['location'])) {
                $current = $respHeaders['location'];
                continue;
            }
            if ($code < 200 || $code >= 300) {
                return array('ok' => false, 'code' => $code, 'error' => 'GitHub returned HTTP ' . $code, 'body' => (string) $body);
            }
            return array('ok' => true, 'code' => $code, 'error' => '', 'body' => (string) $body);
        }
        return array('ok' => false, 'code' => 0, 'error' => 'Too many redirects while contacting GitHub.', 'body' => '');
    }

    protected function downloadToFile(string $url, string $destPath, int $timeout = 120): array
    {
        $res = $this->httpGet($url, array('Accept: application/octet-stream'), $timeout);
        if (!$res['ok']) {
            return $res;
        }
        if (file_put_contents($destPath, $res['body']) === false) {
            return array('ok' => false, 'error' => 'Failed to save downloaded archive to temp storage.');
        }
        return array('ok' => true, 'error' => '');
    }

    protected function extractArchive(string $archivePath, string $stageDir, bool $isZip): array
    {
        if ($isZip) {
            $zip = new \ZipArchive();
            if ($zip->open($archivePath) !== true) {
                return array('ok' => false, 'error' => 'Failed to open downloaded ZIP archive.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = str_replace('\\', '/', $zip->getNameIndex($i));
                if ($entry === '' || $entry[0] === '/' || strpos($entry, '..') !== false) {
                    $zip->close();
                    return array('ok' => false, 'error' => 'Archive contains unsafe path entry.');
                }
            }
            $ok = $zip->extractTo($stageDir);
            $zip->close();
            return $ok
                ? array('ok' => true, 'error' => '')
                : array('ok' => false, 'error' => 'Failed to extract ZIP archive.');
        }

        if (!class_exists('\PharData')) {
            return array('ok' => false, 'error' => 'Neither ZipArchive nor PharData is available.');
        }
        $phar = new \PharData($archivePath);
        $phar->extractTo($stageDir, null, true);
        return array('ok' => true, 'error' => '');
    }

    protected function createRollbackBackup(string $backupName, array $relPaths): string
    {
        $dir = $this->backupDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $this->ensureLogsProtected();

        if (!class_exists('\ZipArchive')) {
            return '';
        }
        $backupPath = $dir . '/' . $backupName;
        $zip = new \ZipArchive();
        if ($zip->open($backupPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return '';
        }
        foreach ($relPaths as $rel) {
            if ($rel === 'config.php' || strpos($rel, 'logs/') === 0 || strpos($rel, '.git/') === 0) {
                continue;
            }
            $full = $this->rootDir . '/' . $rel;
            if (is_file($full)) {
                $zip->addFile($full, $rel);
            }
        }
        $zip->close();

        // Keep only the 2 newest rollback archives
        $existing = glob($dir . '/pre-update-*.zip');
        if (is_array($existing) && count($existing) > 2) {
            rsort($existing);
            foreach (array_slice($existing, 2) as $old) {
                @unlink($old);
            }
        }
        return $backupPath;
    }

    protected function listRelativeFiles(string $baseDir): array
    {
        $out = array();
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($baseDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        $prefixLen = strlen(rtrim($baseDir, '/\\')) + 1;
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile()) {
                $rel = str_replace('\\', '/', substr($file->getPathname(), $prefixLen));
                $out[] = $rel;
            }
        }
        sort($out);
        return $out;
    }

    protected function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    protected function ensureLogsProtected(): void
    {
        $logsDir = $this->rootDir . '/logs';
        if (!is_dir($logsDir)) {
            @mkdir($logsDir, 0755, true);
        }
        $ht = $logsDir . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "Require all denied\n");
        }
    }

    protected function backupDir(): string
    {
        return $this->rootDir . '/logs/backups';
    }

    protected function recordFailure(string $trigger, string $version, string $error): array
    {
        psm_update_conf('update_last_result', json_encode(array(
            'ok' => false,
            'from' => PSM_VERSION,
            'version' => $version,
            'trigger' => $trigger,
            'error' => mb_substr($error, 0, 500),
            'time' => date('Y-m-d H:i:s'),
        ), JSON_UNESCAPED_SLASHES));
        psm_add_log(0, 'system', 'Update failed' . ($version !== '' ? ' (v' . htmlspecialchars($version, ENT_QUOTES, 'UTF-8') . ')' : '') . ': ' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8'));
        return array('ok' => false, 'error' => $error);
    }
}
