<?php

/**
 * PHP Server Monitor
 * Monitor your servers and websites.
 *
 * This file is part of PHP Server Monitor.
 * PHP Server Monitor is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * PHP Server Monitor is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with PHP Server Monitor.  If not, see <http://www.gnu.org/licenses/>.
 *
 * @package     phpservermon
 * @author      Pepijn Over <pep@mailbox.org>
 * @copyright   Copyright (c) 2008-2017 Pepijn Over <pep@mailbox.org>
 * @license     http://www.gnu.org/licenses/gpl.txt GNU GPL v3
 * @version     Release: @package_version@
 * @link        http://www.phpservermonitor.org/
 **/

/**
 * The status class is for checking the status of a server.
 *
 * @see \psm\Util\Server\Updater\StatusNotifier
 * @see \psm\Util\Server\Updater\Autorun
 */
namespace psm\Util\Server\Updater;
use psm\Service\Database;

class StatusUpdater
{
    public $error = '';

    public $header = '';

    public $curl_info = '';

    public $rtime = 0;

    public $status_new = false;

    /**
     * Database service
     * @var \psm\Service\Database $db
     */
    protected $db;

    /**
     * Server id to check
     * @var int $server_id
     */
    protected $server_id;

    /**
     * Server information
     * @var array $server
     */
    protected $server;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * The function its all about. This one checks whether the given ip and port are up and running!
     * If the server check fails it will try one more time, depending on the $max_runs.
     *
     * Please note: if the server is down but has not met the warning threshold, this will return true
     * to avoid any "we are down" events.
     *
     * @todo Get last_output when there is a HTTP 50x error.
     *
     * @param int $server_id
     * @param int $max_runs how many times should the script recheck the server if unavailable. default is 2
     * @return boolean TRUE if server is up, FALSE otherwise
     */
    public function update($server_id, $max_runs = 2)
    {
        $this->server_id = $server_id;
        $this->error = '';
        $this->header = '';
        $this->curl_info = '';
        $this->rtime = 0;

        // get server info from db
        $this->server = $this->db->selectRow(PSM_DB_PREFIX . 'servers', array(
            'server_id' => $server_id,
        ), array(
            'server_id', 'ip', 'port', 'request_method', 'label',
            'type', 'pattern', 'pattern_online', 'post_field',
            'allow_http_status', 'redirect_check', 'header_name',
            'header_value', 'status', 'active', 'warning_threshold',
            'warning_threshold_counter', 'ssl_cert_expiry_days', 'ssl_cert_expired_time', 'timeout', 'website_username',
            'website_password', 'last_offline'
        ));
        if (empty($this->server)) {
            return false;
        }

        switch ($this->server['type']) {
            case 'ping':
                $this->status_new = $this->updatePing($max_runs);
                break;
            case 'service':
                $this->status_new = $this->updateService($max_runs);
                break;
            case 'website':
                $this->status_new = $this->updateWebsite($max_runs);
                break;
        }

        // update server status
        $save = array(
            'last_check' => date('Y-m-d H:i:s'),
            'error' => $this->error,
            'rtime' => $this->rtime
        );
        if (!empty($this->error)) {
            $save['last_error'] = $this->error;
        }

        // log the uptime before checking the warning threshold,
        // so that the warnings can still be reviewed in the server history.
        psm_log_uptime($this->server_id, (int) $this->status_new, $this->rtime);

        if ($this->status_new == true) {
            // if the server is on, add the last_online value and reset the error threshold counter
            $save['status'] = 'on';
            $save['last_online'] = date('Y-m-d H:i:s');
            $save['last_output'] = substr($this->header, 0, 5000);
            $save['warning_threshold_counter'] = 0;
            if ($this->server['status'] == 'off') {
                if (!empty($this->server['last_offline'])) {
                    $online_date = new \DateTime($save['last_online']);
                    $offline_date = new \DateTime($this->server['last_offline']);
                    $difference = $online_date->diff($offline_date);
                    $save['last_offline_duration'] = trim(psm_format_interval($difference));
                }
            }
        } else {
            // server is offline, increase the error counter and set last offline
            $save['warning_threshold_counter'] = $this->server['warning_threshold_counter'] + 1;
            $save['last_error_output'] = empty($this->header) ?
                "Could not get headers. probably HTTP 50x error." : $this->header;

            if ($save['warning_threshold_counter'] < $this->server['warning_threshold']) {
                // the server is offline but the error threshold has not been met yet.
                // so we are going to leave the status "on" for now while we are in a sort of warning state..
                $save['status'] = 'on';
                $this->status_new = true;
            } else {
                $save['status'] = 'off';
                if ($this->server['status'] == 'on') {
                    $save['last_offline'] = $save['last_check'];
                }
            }
        }
        $this->db->save(PSM_DB_PREFIX . 'servers', $save, array('server_id' => $this->server_id));

        return $this->status_new;
    }

    /**
     * Check the current servers ping status
     * @param int $max_runs
     * @param int $run
     * @return boolean
     */
    protected function updatePing($max_runs, $run = 1)
    {
        if ($max_runs == null || $max_runs > 1) {
            $max_runs = 1;
        }
        $result = null;
        $output = array();
        $exitCode = 1;
        $serverIp = $this->server['ip'];
        $isIPv6 = filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $isWindows = stripos(PHP_OS, 'WIN') === 0;

        if ($isWindows) {
            $cmd = 'ping ' . ($isIPv6 ? '-6 ' : '') . '-n ' . (int) $max_runs . ' -w 2000 ' . escapeshellarg($serverIp) . ' 2>&1';
            exec($cmd, $output, $exitCode);
            $fullOutput = implode("\n", $output);
            if ($exitCode === 0 && preg_match('/Received\s*=\s*([1-9]\d*)/i', $fullOutput)) {
                if (preg_match('/Average\s*=\s*(\d+)\s*ms/i', $fullOutput, $matches)) {
                    $result = (float) $matches[1];
                } elseif (preg_match('/time[=<]\s*([\d.]+)\s*ms/i', $fullOutput, $matches)) {
                    $result = (float) $matches[1];
                } else {
                    $result = 0.0;
                }
            }
        } else {
            $pingCommand = $isIPv6 ? 'ping6' : 'ping';
            $txt = exec($pingCommand . ' -c ' . (int) $max_runs . ' ' . escapeshellarg($serverIp) . ' 2>&1', $output, $exitCode);
            // Non-greedy match on filler
            $re1 = '.*?';
            // Uninteresting: float
            $re2 = '[+-]?\\d*\\.\\d+(?![-+0-9\\.])';
            // Non-greedy match on filler
            $re3 = '.*?';
            // Float 1
            $re4 = '([+-]?\\d*\\.\\d+)(?![-+0-9\\.])';
            if (preg_match_all('/' . $re1 . $re2 . $re3 . $re4 . '/is', $txt, $matches)) {
                $result = (float) $matches[1][0];
            }
            if (!empty($output) && substr($output[0], 0, 4) == 'PING' && isset($output[count($output) - 2]) && strpos($output[count($output) - 2], 'packets transmitted')) {
                if ($result === null && $exitCode === 0) {
                    $result = 0.0;
                }
            }
        }

        if (!is_null($result)) {
            $this->header = $output[0] ?? '';
            $status = true;
        } else {
            $this->header = '-';
            $this->error = $output[0] ?? 'Ping failed';
            $status = false;
        }
        // Divide by a thousand to convert to seconds
        $this->rtime = ($result !== null) ? ($result / 1000) : 0;

        // check if server is available and rerun if asked.
        if (!$status && $run < $max_runs) {
            return $this->updatePing($max_runs, $run + 1);
        }
        return $status;
    }

    /**
     * Check the current server as a service
     * @param int $max_runs
     * @param int $run
     * @return boolean
     */
    protected function updateService($max_runs, $run = 1)
    {
        $timeout = ($this->server['timeout'] === null || intval($this->server['timeout']) <= 0) ?
            PSM_CURL_TIMEOUT : intval($this->server['timeout']);
        $errno = 0;
        // save response time
        $starttime = microtime(true);

        $serverIp = $this->server['ip'];
        if (filter_var($serverIp,FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false){
            $serverIp = "[$serverIp]";
        }
        $fp = @fsockopen($serverIp, $this->server['port'], $errno, $this->error, $timeout);

        $status = ($fp === false) ? false : true;
        $this->rtime = (microtime(true) - $starttime);

        if (is_resource($fp)) {
            fclose($fp);
        }

        // check if server is available and rerun if asked.
        if (!$status && $run < $max_runs) {
            return $this->updateService($max_runs, $run + 1);
        }

        return $status;
    }

    /**
     * Check the current server as a website
     * @param int $max_runs
     * @param int $run
     * @return boolean
     */
    protected function updateWebsite($max_runs, $run = 1)
    {
        $starttime = microtime(true);

        // We're only interested in the header, because that should tell us plenty!
        // unless we have a pattern to search for!
        $curl_result = psm_curl_get(
            $this->server['ip'],
            true,
            ($this->server['pattern'] == '' ? false : true),
            $this->server['timeout'],
            true,
            $this->server['website_username'],
            psm_password_decrypt($this->server['server_id'] .
                psm_get_conf('password_encrypt_key'), $this->server['website_password']),
            $this->server['request_method'],
            $this->server['post_field']
        );
        $this->header = $curl_result['exec'];
        $this->curl_info = $curl_result['info'];

        $this->rtime = (microtime(true) - $starttime);

        // Parse the final HTTP status line across redirect header blocks (ignoring body)
        $raw_exec = (string) $curl_result['exec'];
        $header_blocks = array();
        $remaining = $raw_exec;
        while (preg_match('/^HTTP\/(?:\d+(?:\.\d+)?)\s+\d{3}/i', $remaining)) {
            $pos = strpos($remaining, "\r\n\r\n");
            if ($pos === false) {
                $header_blocks[] = $remaining;
                $remaining = '';
                break;
            }
            $header_blocks[] = substr($remaining, 0, $pos);
            $remaining = ltrim(substr($remaining, $pos + 4), "\r\n");
        }
        $last_header_block = !empty($header_blocks) ? end($header_blocks) : '';
        $status_line = strtok($last_header_block, "\r\n");
        $code_matches = array();
        $has_status = $status_line !== false && preg_match('/^HTTP\/(?:\d+(?:\.\d+)?)\s+(\d{3})\s?(.*)$/i', trim($status_line), $code_matches);

        $fallback_code = (int) ($curl_result['info']['http_code'] ?? 0);
        if (!$has_status && $fallback_code <= 0) {
            // somehow we dont have a proper response.
            $this->error = 'TIMEOUT ERROR: no response from server';
            $result = false;
        } else {
            $code = $has_status ? $code_matches[1] : (string) $fallback_code;
            $msg = $has_status ? trim($code_matches[2]) : '';

            $allow_http_status = array_filter(array_map('trim', explode("|", (string) $this->server['allow_http_status'])));
            // All status codes starting with a 4 or higher mean trouble!
            if (substr($code, 0, 1) >= '4' && !in_array($code, $allow_http_status, true)) {
                $this->error = "HTTP STATUS ERROR: " . $code . ($msg !== '' ? ' ' . $msg : '');
                $result = false;
            } else {
                $result = true;

                // Okay, the HTTP status is good : 2xx or 3xx. Now we have to test the pattern if it's set up
                if ($this->server['pattern'] != '') {
                    // Check to see if the body should not contain specified pattern
                    // Check to see if the pattern was [not] found.
                    if (
                        ($this->server['pattern_online'] == 'yes') ==
                        !@preg_match(
                            '~' . addcslashes($this->server['pattern'], '~') . '~i',
                            $raw_exec
                        )
                    ) {
                        $this->error = "TEXT ERROR : Pattern '{$this->server['pattern']}' " .
                            ($this->server['pattern_online'] == 'yes' ? 'not' : 'was') .
                            ' found.';
                        $result = false;
                    }
                }

                // Check if the website redirects to another domain
                if ($this->server['redirect_check'] == 'bad' && count($header_blocks) > 1) {
                    $first_host = parse_url($this->server['ip'], PHP_URL_HOST);
                    $final_url = (string) ($curl_result['info']['url'] ?? '');
                    $final_host = $final_url !== '' ? parse_url($final_url, PHP_URL_HOST) : null;
                    if ($first_host && $final_host) {
                        $norm_first = preg_replace('/^www\./i', '', strtolower($first_host));
                        $norm_final = preg_replace('/^www\./i', '', strtolower($final_host));
                        if ($norm_first !== $norm_final) {
                            $this->error = "The IP/URL redirects to another domain ({$final_host}).";
                            $result = false;
                        }
                    }
                }

                // Should we check a header on the final response?
                if ($this->server['header_name'] != '' && $this->server['header_value'] != '') {
                    $header_flag = false;
                    $header_text = $last_header_block !== '' ? $last_header_block : $raw_exec;
                    foreach (explode("\r\n", $header_text) as $i => $line) {
                        if ($i === 0 || strpos($line, ':') === false) {
                            continue;
                        }
                        list($key, $value) = explode(':', $line, 2);
                        $value = ltrim($value);
                        if (strcasecmp(trim($key), $this->server['header_name']) === 0) {
                            if (@preg_match('~' . addcslashes($this->server['header_value'], '~') . '~i', $value)) {
                                $header_flag = true;
                                break;
                            }
                        }
                    }

                    if (!$header_flag) {
                        $this->error = "HEADER ERROR: Header '{$this->server['header_name']}' did not match expected value.";
                        $result = false;
                    }
                }
            }
        }

        // Check ssl cert just when other error is not already in...
        if ($result !== false) {
            $this->checkSsl($this->server, $this->error, $result);
        }

        // check if server is available and rerun if asked.
        if (!$result && $run < $max_runs) {
            return $this->updateWebsite($max_runs, $run + 1);
        }

        return $result;
    }

    /**
     * Get the error returned by the update function
     *
     * @return string
     */
    public function getError()
    {
        return $this->error;
    }

    /**
     * Get the response time of the server
     *
     * @return string
     */
    public function getRtime()
    {
        return $this->rtime;
    }

    /**
     *  Check if a server speaks SSL and if the certificate is not expired.
     * @param string $error
     * @param bool $result
     */
    private function checkSsl($server, &$error, &$result)
    {
        (new \psm\Util\Install\Installer($this->db))->ensureSchema410();

        if (!empty($this->curl_info['certinfo'][0]['Expire date'])) {
            $expire_raw = (string) $this->curl_info['certinfo'][0]['Expire date'];
            $cert_expiration_date = strtotime($expire_raw);
            if ($cert_expiration_date !== false) {
                $days_left = (int) floor(($cert_expiration_date - time()) / 86400);
                $save = array('ssl_cert_days' => $days_left);

                if ((int) $server['ssl_cert_expiry_days'] > 0) {
                    if ($days_left < 0) {
                        $error = psm_get_lang('servers', 'ssl_cert_expired') . ' '
                            . psm_timespan($cert_expiration_date) . ($error !== '' ? "\n\n" . $error : '');
                        $save['ssl_cert_expired_time'] = $days_left;
                        $result = false;
                    } elseif ($days_left < (int) $server['ssl_cert_expiry_days']) {
                        $this->header = psm_get_lang('servers', 'ssl_cert_expiring') . ' '
                            . psm_date(date('Y-m-d H:i:s', $cert_expiration_date))
                            . "\n\n" . $this->header;
                        $save['ssl_cert_expired_time'] = $days_left - (int) $server['ssl_cert_expiry_days'];
                    } else {
                        $save['ssl_cert_expired_time'] = null;
                    }
                } else {
                    $save['ssl_cert_expired_time'] = null;
                }
                $this->db->save(PSM_DB_PREFIX . 'servers', $save, array('server_id' => $this->server_id));
            }
        } elseif (stripos((string) $server['ip'], 'https://') !== 0) {
            $this->db->save(
                PSM_DB_PREFIX . 'servers',
                array('ssl_cert_days' => null, 'ssl_cert_expired_time' => null),
                array('server_id' => $this->server_id)
            );
        }
    }
}
