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
 * @author      Michael Greenhill
 * @author      Pepijn Over <pep@mailbox.org>
 * @copyright   Copyright (c) 2008-2017 Pepijn Over <pep@mailbox.org>
 * @license     http://www.gnu.org/licenses/gpl.txt GNU GPL v3
 * @version     Release: @package_version@
 * @link        http://www.phpservermonitor.org/
 **/

namespace psm\Module\Server\Controller;

use psm\Service\Database;

/**
 * Status module
 */
class StatusController extends AbstractServerController
{

    public function __construct(Database $db, \Twig\Environment $twig)
    {
        parent::__construct($db, $twig);

        $this->setMinUserLevelRequired(PSM_USER_ANONYMOUS);
        $this->setCSRFKey('status');
        $this->setActions(array('index', 'saveLayout'), 'index');
    }

    /**
     * Prepare the template to show a list of all servers
     */
    protected function executeIndex()
    {
        // set background color to black
        $this->black_background = true;
        $this->twig->addGlobal('subtitle', psm_get_lang('menu', 'server_status'));

        // add header accessories
        $layout = $this->getUser()->getUserPref('status_layout', 0);
        $layout_data = array(
            'label_none' => psm_get_lang('system', 'none'),
            'label_last_check' => psm_get_lang('servers', 'last_check'),
            'label_last_online' => psm_get_lang('servers', 'last_online'),
            'label_last_offline' => psm_get_lang('servers', 'last_offline'),
            'label_online' => psm_get_lang('servers', 'online'),
            'label_offline' => psm_get_lang('servers', 'offline'),
            'label_rtime' => psm_get_lang('servers', 'latency'),
            'block_layout_active' => ($layout == 0) ? 'active' : '',
            'list_layout_active' => ($layout != 0) ? 'active' : '',
            'label_add_server' => psm_get_lang('system', 'add_new'),
            'layout' => $layout,
            'url_save' => psm_build_url(array('mod' => 'server', 'action' => 'edit')),
        );
        $auto_refresh_seconds = (int) psm_get_conf('auto_refresh_servers', 0);
        if ($this->isPublicPanel() && $auto_refresh_seconds <= 0) {
            $auto_refresh_seconds = 60;
        }
        if ($auto_refresh_seconds > 0) {
            $this->twig->addGlobal('auto_refresh', true);
            $this->twig->addGlobal('auto_refresh_seconds', $auto_refresh_seconds);
        }
        $layout_data['auto_refresh_seconds'] = $auto_refresh_seconds;

        $this->setHeaderAccessories($this->twig->render('module/server/status/header.tpl.html', $layout_data));

        $this->addFooter(false);

        // get the active servers from database
        $servers = $this->getServers();

        $layout_data['servers_offline'] = array();
        $layout_data['servers_warning'] = array();
        $layout_data['servers_online'] = array();

        $uptime_strips = $this->getUptimeStrips();
        $uptime_30d = $this->getUptime30d();
        $latency_sum = 0.0;
        $latency_count = 0;
        $max_last_check_ts = 0;
        $overall_30d_up = 0;
        $overall_30d_total = 0;

        foreach ($servers as $server) {
            if ($server['active'] == 'no') {
                continue;
            }
            $sid = (int) $server['server_id'];
            $lc_ts = !empty($server['last_check']) && $server['last_check'] !== '0000-00-00 00:00:00'
                ? (int) strtotime((string) $server['last_check']) : 0;
            if ($lc_ts > $max_last_check_ts) {
                $max_last_check_ts = $lc_ts;
            }

            $server['last_checked_nice'] = psm_timespan($server['last_check']);
            $server['last_online_nice'] = psm_timespan($server['last_online']);
            $server['last_offline_nice'] = psm_timespan($server['last_offline']);
            $server['last_offline_duration_nice'] = "";
            if ($server['last_offline_nice'] != psm_get_lang('system', 'never') && !empty($server['last_offline_duration'])) {
                $server['last_offline_duration_nice'] = "(" . $server['last_offline_duration'] . ")";
            }
            $server['url_view'] = psm_build_url(
                array('mod' => 'server', 'action' => 'view', 'id' => $sid, 'back_to' => 'server_status')
            );
            $server['url_check'] = psm_build_url(
                array('mod' => 'server', 'action' => 'check', 'id' => $sid)
            );
            $server['rtime_ms'] = $server['rtime'] !== null ? (int) round((float) $server['rtime'] * 1000) : null;
            $server['strip'] = $uptime_strips[$sid]['buckets'] ?? array_fill(0, 24, 'none');
            $server['uptime_24h'] = $uptime_strips[$sid]['uptime'] ?? null;
            $server['uptime_30d'] = $uptime_30d[$sid]['pct'] ?? null;
            if (isset($uptime_30d[$sid])) {
                $overall_30d_up += $uptime_30d[$sid]['up'];
                $overall_30d_total += $uptime_30d[$sid]['total'];
            }
            $server['type_label'] = psm_get_lang('servers', 'type_' . $server['type']);

            // Defense in depth: strip sensitive host/error data from anonymous public payloads
            if ($this->isPublicPanel()) {
                $server['ip'] = '';
                $server['port'] = '';
                $server['error'] = '';
                $server['last_error'] = '';
                $server['last_error_output'] = '';
                $server['last_output'] = '';
            }

            if ($server['status'] == 'on' && $server['rtime'] !== null) {
                $latency_sum += (float) $server['rtime'];
                $latency_count++;
            }

            if ($server['status'] == "off") {
                $layout_data['servers_offline'][] = $server;
            } elseif ($server['warning_threshold_counter'] > 0) {
                $layout_data['servers_warning'][] = $server;
            } elseif ($server['ssl_cert_expired_time'] !== null && $server['ssl_cert_expiry_days'] > 0) {
                $layout_data['servers_warning'][] = $server;
            } else {
                $layout_data['servers_online'][] = $server;
            }
        }

        $total_count = count($layout_data['servers_offline']) + count($layout_data['servers_warning'])
            + count($layout_data['servers_online']);
        $offline_count = count($layout_data['servers_offline']);
        $warning_count = count($layout_data['servers_warning']);
        $online_count = count($layout_data['servers_online']);

        if ($total_count === 0) {
            $overall = array(
                'state' => 'operational',
                'cls' => 'is-paused',
                'icon' => 'activity',
                'title' => 'No Public Services',
                'subtitle' => 'No monitors are currently published to this status page.',
            );
        } elseif ($offline_count === $total_count) {
            $overall = array(
                'state' => 'major_outage',
                'cls' => 'is-down',
                'icon' => 'x-octagon-fill',
                'title' => 'Major System Outage',
                'subtitle' => $offline_count . ' of ' . $total_count . ' monitored services are currently offline.',
            );
        } elseif ($offline_count > 0) {
            $overall = array(
                'state' => 'partial_outage',
                'cls' => 'is-down',
                'icon' => 'exclamation-octagon-fill',
                'title' => 'Partial System Outage',
                'subtitle' => $offline_count . ' of ' . $total_count . ' services offline, ' . $online_count . ' operational.',
            );
        } elseif ($warning_count > 0) {
            $overall = array(
                'state' => 'degraded',
                'cls' => 'is-warn',
                'icon' => 'exclamation-triangle-fill',
                'title' => 'Degraded Performance',
                'subtitle' => $warning_count . ' of ' . $total_count . ' services experiencing degraded status.',
            );
        } else {
            $overall = array(
                'state' => 'operational',
                'cls' => 'is-up',
                'icon' => 'check-circle-fill',
                'title' => 'All Systems Operational',
                'subtitle' => 'All ' . $total_count . ' monitored service' . ($total_count === 1 ? '' : 's') . ' operating normally.',
            );
        }
        $overall['uptime_30d'] = $overall_30d_total > 0
            ? round(($overall_30d_up / $overall_30d_total) * 100, 2)
            : null;
        $overall['last_check_nice'] = $max_last_check_ts > 0 ? psm_timespan($max_last_check_ts) : 'Never';
        $layout_data['overall'] = $overall;
        $this->overall_status_class = $overall['cls'];

        if ($this->isPublicPanel()) {
            $layout_data['public_incidents'] = $this->getPublicIncidents();
        }

        $layout_data['kpi'] = array(
            'total' => $total_count,
            'online' => $online_count,
            'warning' => $warning_count,
            'offline' => $offline_count,
            'latency_ms' => $latency_count > 0 ? (int) round($latency_sum / $latency_count * 1000) : null,
        );
        $layout_data['label_uptime'] = psm_get_lang('servers', 'uptime');
        $layout_data['label_type'] = psm_get_lang('servers', 'type');
        $layout_data['csrf_server_token'] = hash_hmac('sha256', 'server', (string) $this->getUser()->getSession()->get('csrf_token2'));

        if ($this->isXHR() || isset($_SERVER["HTTP_X_REQUESTED_WITH"])) {
            $this->xhr = true;
            //disable auto refresh in ajax return html
            $layout_data["auto_refresh"] = 0;
        }

        return $this->twig->render('module/server/status/index.tpl.html', $layout_data);
    }

    /**
     * Compute 30-day uptime percentage per server combining archived daily history + recent unarchived checks.
     * @return array<int, array{up: int, total: int, pct: float|null}>
     */
    protected function getUptime30d()
    {
        $agg = array();
        $histStart = date('Y-m-d', strtotime('-30 days'));
        $histRows = $this->db->execute(
            'SELECT `server_id`, SUM(`checks_total`) AS `total`, SUM(`checks_failed`) AS `failed`
                FROM `' . PSM_DB_PREFIX . 'servers_history`
                WHERE `date` >= :start GROUP BY `server_id`',
            array('start' => $histStart)
        );
        foreach ((array) $histRows as $row) {
            $sid = (int) $row['server_id'];
            $total = (int) $row['total'];
            $failed = (int) $row['failed'];
            $agg[$sid] = array('up' => max(0, $total - $failed), 'total' => $total);
        }

        // Also include recent checks from servers_uptime not yet archived (last 7 days)
        $latestHistDate = array();
        foreach ((array) $this->db->query(
            'SELECT `server_id`, MAX(`date`) AS `max_d` FROM `' . PSM_DB_PREFIX . 'servers_history` GROUP BY `server_id`'
        ) as $row) {
            $latestHistDate[(int) $row['server_id']] = (string) $row['max_d'];
        }
        $upStart = date('Y-m-d H:i:s', strtotime('-30 days'));
        $upRows = $this->db->execute(
            'SELECT `server_id`, `date`, `status` FROM `' . PSM_DB_PREFIX . 'servers_uptime` WHERE `date` >= :start',
            array('start' => $upStart)
        );
        foreach ((array) $upRows as $row) {
            $sid = (int) $row['server_id'];
            $rowDay = substr((string) $row['date'], 0, 10);
            if (isset($latestHistDate[$sid]) && $rowDay <= $latestHistDate[$sid]) {
                continue; // already counted in servers_history
            }
            if (!isset($agg[$sid])) {
                $agg[$sid] = array('up' => 0, 'total' => 0);
            }
            $agg[$sid]['total']++;
            if ((int) $row['status'] === 1) {
                $agg[$sid]['up']++;
            }
        }

        $out = array();
        foreach ($agg as $sid => $d) {
            $out[$sid] = array(
                'up' => $d['up'],
                'total' => $d['total'],
                'pct' => $d['total'] > 0 ? round(($d['up'] / $d['total']) * 100, 2) : null,
            );
        }
        return $out;
    }

    /**
     * Fetch sanitized public status transitions from the last 7 days.
     * Never exposes IPs, ports, URLs, or raw error messages.
     * @return array
     */
    protected function getPublicIncidents()
    {
        $since = date('Y-m-d H:i:s', strtotime('-7 days'));
        $rows = $this->db->execute(
            'SELECT `s`.`label`, `l`.`message`, `l`.`datetime`
                FROM `' . PSM_DB_PREFIX . 'log` AS `l`
                JOIN `' . PSM_DB_PREFIX . 'servers` AS `s` ON `s`.`server_id` = `l`.`server_id`
                WHERE `l`.`type` = \'status\'
                    AND `s`.`public` = \'yes\'
                    AND `s`.`active` = \'yes\'
                    AND `l`.`datetime` >= :since
                ORDER BY `l`.`datetime` DESC
                LIMIT 15',
            array('since' => $since)
        );
        $incidents = array();
        foreach ((array) $rows as $row) {
            $msg = (string) ($row['message'] ?? '');
            $isRecovery = (bool) preg_match('/\b(online|running|back up|recovered)\b/i', $msg);
            $incidents[] = array(
                'server_label' => (string) $row['label'],
                'event_type' => $isRecovery ? 'recovered' : 'outage',
                'summary' => $isRecovery ? 'Service recovered and is operational' : 'Service outage detected',
                'datetime_nice' => psm_timespan($row['datetime']),
                'datetime_iso' => date('Y-m-d H:i T', (int) strtotime((string) $row['datetime'])),
            );
        }
        return $incidents;
    }

    /**
     * Build 24 hourly uptime buckets per server for the last 24 hours.
     * Each bucket is one of: up, partial, down, none.
     * @return array server_id => ['buckets' => string[24], 'uptime' => float|null]
     */
    protected function getUptimeStrips()
    {
        $now = time();
        $start = $now - 24 * 3600;
        $rows = $this->db->execute(
            'SELECT `server_id`, `date`, `status` FROM `' . PSM_DB_PREFIX . 'servers_uptime`
                WHERE `date` >= :start ORDER BY `date` ASC',
            array('start' => date('Y-m-d H:i:s', $start))
        );
        $agg = array();
        foreach ((array) $rows as $row) {
            $sid = (int) $row['server_id'];
            $idx = (int) floor((strtotime($row['date']) - $start) / 3600);
            $idx = max(0, min(23, $idx));
            if (!isset($agg[$sid])) {
                $agg[$sid] = array('up' => array_fill(0, 24, 0), 'total' => array_fill(0, 24, 0));
            }
            $agg[$sid]['total'][$idx]++;
            if ((int) $row['status'] === 1) {
                $agg[$sid]['up'][$idx]++;
            }
        }
        $result = array();
        foreach ($agg as $sid => $data) {
            $buckets = array();
            for ($i = 0; $i < 24; $i++) {
                $t = $data['total'][$i];
                $u = $data['up'][$i];
                $buckets[] = $t === 0 ? 'none' : ($u === $t ? 'up' : ($u === 0 ? 'down' : 'partial'));
            }
            $total = array_sum($data['total']);
            $result[$sid] = array(
                'buckets' => $buckets,
                'uptime' => $total > 0 ? round(array_sum($data['up']) / $total * 100, 2) : null,
            );
        }
        return $result;
    }

    protected function executeSaveLayout()
    {
        if ($this->isXHR()) {
            $layout = psm_POST('layout', 0);
            if ($this->getUser()->isUserLoggedIn()) {
                $this->getUser()->setUserPref('status_layout', $layout);
            }

            $response = new \Symfony\Component\HttpFoundation\JsonResponse();
            $response->setData(array(
                'layout' => $layout,
            ));
            return $response;
        }
    }
}
