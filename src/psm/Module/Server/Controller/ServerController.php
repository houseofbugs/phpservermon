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

namespace psm\Module\Server\Controller;

use psm\Service\Database;

/**
 * Server module. Add/edit/delete servers, show a list of all servers etc.
 */
class ServerController extends AbstractServerController
{

    /**
     * Current server id
     * @var int|\PDOStatement $server_id
     */
    protected $server_id;

    public function __construct(Database $db, \Twig\Environment $twig)
    {
        parent::__construct($db, $twig);

        $this->server_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

        $this->setCSRFKey('server');
        $this->setActions(array(
            'index', 'edit', 'save', 'delete', 'view', 'togglePublic', 'toggleActive', 'check', 'bulk',
        ), 'index');

        // make sure only admins are allowed to edit/delete servers:
        $this->setMinUserLevelRequiredForAction(PSM_USER_ADMIN, array(
            'delete', 'edit', 'save', 'togglePublic', 'toggleActive', 'bulk',
        ));
        $this->twig->addGlobal('subtitle', psm_get_lang('menu', 'server'));
    }

    /**
     * Prepare the template to show a list of all servers
     */
    protected function executeIndex()
    {
        $tpl_data = $this->getLabels();
        $tpl_data['user_level'] = $this->getUser()->getUserLevel();
        $sidebar = new \psm\Util\Module\Sidebar($this->twig);
        $this->setSidebar($sidebar);

        // check if user is admin, in that case we add the buttons
        if ($this->getUser()->getUserLevel() == PSM_USER_ADMIN) {
            $modal = new \psm\Util\Module\Modal($this->twig, 'delete', \psm\Util\Module\Modal::MODAL_TYPE_DANGER);
            $this->addModal($modal);
            $modal->setTitle(psm_get_lang('servers', 'delete_title'));
            $modal->setMessage(psm_get_lang('servers', 'delete_message'));
            $modal->setOKButtonLabel(psm_get_lang('system', 'delete'));

            $sidebar->addButton(
                'add_new',
                psm_get_lang('system', 'add_new'),
                psm_build_url(array('mod' => 'server', 'action' => 'edit')),
                'plus',
                'success',
                psm_get_lang('system', 'add_new')
            );
        }

        $sidebar->addButton(
            'update',
            psm_get_lang('menu', 'server_update'),
            psm_build_url(array('mod' => 'server_update')),
            'sync-alt',
            'primary',
            psm_get_lang('menu', 'server_update')
        );

        $servers = $this->getServers();
        $server_count = count($servers);
        $target_counts = array();
        foreach ((array) $this->db->query('SELECT `server_id`, COUNT(*) AS `cnt` FROM `' . PSM_DB_PREFIX
            . 'servers_targets` GROUP BY `server_id`') as $row) {
            $target_counts[(int) $row['server_id']] = (int) $row['cnt'];
        }

        $filter_counts = array('all' => $server_count, 'online' => 0, 'warning' => 0, 'offline' => 0, 'paused' => 0);
        for ($x = 0; $x < $server_count; $x++) {
            if ($servers[$x]['type'] == 'website') {
                // add link to label
                $ip = $servers[$x]['ip'];
                $servers[$x]['ip'] = '<a href="' . $servers[$x]['ip'] .
                    '" target="_blank" rel="noopener">' . $ip . '</a>';
            }
            if ($servers[$x]['type'] == 'ping') {
                $servers[$x]['port'] = '';
            }
            if (($servers[$x]['active'] == 'yes')) {
                $servers[$x]['active_title'] = psm_get_lang('servers', 'monitoring');
            } else {
                $servers[$x]['active_title'] = psm_get_lang('servers', 'no_monitoring');
            }

            $servers[$x] = $this->formatServer($servers[$x]);
            $servers[$x]['target_count'] = $target_counts[(int) $servers[$x]['server_id']] ?? 0;

            if ($servers[$x]['active'] !== 'yes') {
                $servers[$x]['filter_state'] = 'paused';
                $filter_counts['paused']++;
            } elseif ($servers[$x]['status'] === 'off') {
                $servers[$x]['filter_state'] = 'offline';
                $filter_counts['offline']++;
            } elseif ($servers[$x]['status'] === 'warning') {
                $servers[$x]['filter_state'] = 'warning';
                $filter_counts['warning']++;
            } else {
                $servers[$x]['filter_state'] = 'online';
                $filter_counts['online']++;
            }
        }
        $tpl_data['servers'] = $servers;
        $tpl_data['filter_counts'] = $filter_counts;
        $tpl_data['url_bulk'] = psm_build_url(array('mod' => 'server', 'action' => 'bulk'));
        $tpl_data['csrf_server_token'] = hash_hmac('sha256', 'server', (string) $this->getUser()->getSession()->get('csrf_token2'));

        $tpl_data['config']['email'] = psm_get_conf('email_status');

        return $this->twig->render('module/server/server/list.tpl.html', $tpl_data);
    }

    /**
     * Prepare the template to show the update screen for a single server
     */
    protected function executeEdit()
    {
        $back_to = isset($_GET['back_to']) ? $_GET['back_to'] : '';

        $modal = new \psm\Util\Module\Modal($this->twig, 'delete', \psm\Util\Module\Modal::MODAL_TYPE_DANGER);
        $this->addModal($modal);
        $modal->setTitle(psm_get_lang('servers', 'delete_title'));
        $modal->setMessage(psm_get_lang('servers', 'delete_message'));
        $modal->setOKButtonLabel(psm_get_lang('system', 'delete'));

        $tpl_data = $this->getLabels();
        $tpl_data['edit_server_id'] = $this->server_id;
        $tpl_data['url_save'] = psm_build_url(array(
            'mod' => 'server',
            'action' => 'save',
            'id' => $this->server_id,
            'back_to' => $back_to,
        ));
        $tpl_data['url_delete'] = psm_build_url(array(
            'mod' => 'server',
            'action' => 'delete',
            'id' => $this->server_id,
        ));

        // depending on where the user came from, add the go back url:
        if ($back_to == 'view' && $this->server_id > 0) {
            $tpl_data['url_go_back'] = psm_build_url(
                array('mod' => 'server', 'action' => 'view', 'id' => $this->server_id)
            );
        } else {
            $tpl_data['url_go_back'] = psm_build_url(array('mod' => 'server'));
        }

        $tpl_data['users'] = $this->db->select(PSM_DB_PREFIX . 'users', null, array('user_id', 'name'), '', 'name');
        $target_manager = new \psm\Util\Notify\TargetManager($this->db);
        $all_targets = $target_manager->all();

        switch ($this->server_id) {
            case 0:
                // insert mode
                $tpl_data['titlemode'] = psm_get_lang('system', 'insert');
                $tpl_data['edit_value_warning_threshold'] = '1';
                $tpl_data['edit_value_check_interval'] = '1';
                $tpl_data['edit_active_selected'] = 'yes';
                $tpl_data['edit_public_selected'] = 'no';
                $tpl_data['edit_email_selected'] = 'yes';
                $user_idc_selected = array_map('intval', (array) psm_POST('user_id', array($this->getUser()->getUserId())));
                $target_idc_selected = array();
                foreach ($all_targets as $t) {
                    if ((int) $t['is_default'] === 1) {
                        $target_idc_selected[] = (int) $t['target_id'];
                    }
                }
                if (!empty($_POST)) {
                    $target_idc_selected = array_map('intval', (array) psm_POST('target_id', array()));
                }

                $edit_server = $_POST;
                break;
            default:
                // edit mode
                // get server entry
                $edit_server = $this->getServers($this->server_id);
                if (empty($edit_server)) {
                    $this->addMessage(psm_get_lang('servers', 'error_server_no_match'), 'error');
                    return $this->runAction('index');
                }
                $tpl_data['titlemode'] = psm_get_lang('system', 'edit') . ' ' . $edit_server['label'];

                $user_idc_selected = $this->getServerUsers($this->server_id);
                $target_idc_selected = $target_manager->serverTargetIds($this->server_id);
                break;
        }

        foreach ($tpl_data['users'] as &$user) {
            $user['id'] = $user['user_id'];
            unset($user['user_id']);
            $user['label'] = $user['name'];
            unset($user['name']);
            if (in_array($user['id'], $user_idc_selected)) {
                $user['edit_selected'] = 'selected="selected"';
            }
        }
        unset($user);

        $tpl_data['targets'] = array();
        foreach ($all_targets as $t) {
            $tpl_data['targets'][] = array(
                'id' => $t['target_id'],
                'label' => $t['name'] . ' (' . ($t['type_def']['label'] ?? $t['type']) . ')'
                    . ((int) $t['active'] === 1 ? '' : ' — paused'),
                'edit_selected' => in_array((int) $t['target_id'], $target_idc_selected) ? 'selected="selected"' : '',
            );
        }
        $tpl_data['url_targets'] = psm_build_url(array('mod' => 'target'));

        if (!empty($edit_server)) {
            // attempt to prefill previously posted fields
            foreach ($edit_server as $key => $value) {
                $edit_server[$key] = psm_POST($key, $value);
            }

            $tpl_data = array_merge($tpl_data, array(
                'edit_value_label' => $edit_server['label'],
                'edit_value_ip' => $edit_server['ip'],
                'edit_value_port' => $edit_server['port'],
                'edit_value_request_method' => $edit_server['request_method'],
                'edit_value_post_field' => $edit_server['post_field'],
                'edit_value_timeout' => $edit_server['timeout'],
                'edit_value_check_interval' => $edit_server['check_interval'] ?? 1,
                'edit_value_pattern' => $edit_server['pattern'],
                'edit_pattern_selected_' . $edit_server['pattern_online'] => 'selected="selected"',
                'edit_redirect_check_selected_' . $edit_server['redirect_check'] => 'selected="selected"',
                'edit_value_allow_http_status' => $edit_server['allow_http_status'],
                'edit_value_header_name' => $edit_server['header_name'],
                'edit_value_header_value' => $edit_server['header_value'],
                'edit_value_warning_threshold' => $edit_server['warning_threshold'],
                'edit_value_website_username' => $edit_server['website_username'],
                'edit_value_website_password' => empty($edit_server['website_password']) ? '' :
                    sha1($edit_server['website_password']),
                'edit_value_ssl_cert_expiry_days' => $edit_server['ssl_cert_expiry_days'],
                'edit_type_selected_' . $edit_server['type'] => 'selected="selected"',
                'edit_active_selected' => $edit_server['active'] ?? 'yes',
                'edit_public_selected' => $edit_server['public'] ?? 'no',
                'edit_email_selected' => $edit_server['email'] ?? 'yes',
            ));
        }

        $tpl_data['warning_email'] = psm_get_conf('email_status') == 0;
        $tpl_data['label_warning_email'] = psm_get_lang('servers', 'warning_notifications_disabled_email');

        return $this->twig->render('module/server/server/update.tpl.html', $tpl_data);
    }

    /**
     * Executes the saving of one of the servers
     */
    protected function executeSave()
    {
        if (empty($_POST)) {
            // dont process anything if no data has been posted
            return $this->executeIndex();
        }

        // We need the server id to encrypt the password. Encryption will be done after the server is added
        $encrypted_password = '';
        
        if (!empty($_POST['website_password'])) {
            $new_password = psm_POST('website_password');

            if ($this->server_id > 0) {
                $edit_server = $this->getServers($this->server_id);
                $hash = sha1($edit_server['website_password']);

                if ($new_password == $hash) {
                    $encrypted_password = $edit_server['website_password'];
                } else {
                    $encrypted_password = psm_password_encrypt(strval($this->server_id) .
                        psm_get_conf('password_encrypt_key'), $new_password);
                }
            }
        }

        $clean = array(
            'label' => trim(strip_tags(psm_POST('label', ''))),
            'ip' => trim(strip_tags(psm_POST('ip', ''))),
            'timeout' => (isset($_POST['timeout']) && intval($_POST['timeout']) > 0) ? intval($_POST['timeout']) : 10,
            'check_interval' => (isset($_POST['check_interval']) && intval($_POST['check_interval']) > 0)
                ? intval($_POST['check_interval']) : 1,
            'website_username' => psm_POST('website_username'),
            'website_password' => $encrypted_password,
            'port' => intval(psm_POST('port', 0)),
            'request_method' => empty(psm_POST('request_method')) ? null : psm_POST('request_method'),
            'post_field' => empty(psm_POST('post_field')) ? null : psm_POST('post_field'),
            'type' => psm_POST('type', ''),
            'pattern' => psm_POST('pattern', ''),
            'pattern_online' => in_array(psm_POST('pattern_online'), array('yes', 'no')) ?
                psm_POST('pattern_online') : 'yes',
            'redirect_check' => in_array(psm_POST('redirect_check'), array('ok', 'bad')) ?
                psm_POST('redirect_check') : 'bad',
            'allow_http_status' => psm_POST('allow_http_status', ''),
            'header_name' => psm_POST('header_name', ''),
            'header_value' => psm_POST('header_value', ''),
            'warning_threshold' => intval(psm_POST('warning_threshold', 0)),
            'ssl_cert_expiry_days' => intval(psm_POST('ssl_cert_expiry_days', 1)),
            'active' => in_array(psm_POST('active'), array('yes', 'no')) ? psm_POST('active') : 'no',
            'public' => in_array(psm_POST('public'), array('yes', 'no')) ? psm_POST('public') : 'no',
            'email' => in_array(psm_POST('email'), array('yes', 'no')) ? psm_POST('email') : 'no',
        );
        // make sure websites start with http://
        if (
            $clean['type'] == 'website' &&
                substr($clean['ip'], 0, 4) != 'http' &&
                substr($clean['ip'], 0, 3) != 'rdp'
        ) {
            $clean['ip'] = 'http://' . $clean['ip'];
        }

        if ($clean['request_method'] == null) {
            $clean['post_field'] = null;
        }

        // validate the lot
        $server_validator = new \psm\Util\Server\ServerValidator($this->db);

        // format port from http, https or rdp url
        if ($clean['type'] == 'website') {
            $tmp = parse_url($clean["ip"]);
            if (isset($tmp["port"])) {
                $clean["port"] = $tmp["port"];
            } elseif ($tmp["scheme"] === "https") {
                $clean["port"] = 443;
            } elseif ($tmp["scheme"] === "http") {
                $clean["port"] = 80;
            } elseif ($tmp["scheme"] === "rdp") {
                $clean["port"] = 3389;
            }
        }

        try {
            if ($this->server_id > 0) {
                $server_validator->serverId($this->server_id);
            }
            $server_validator->label($clean['label']);
            $server_validator->type($clean['type']);
            $server_validator->ip($clean['ip'], $clean['type']);
            $server_validator->warningThreshold($clean['warning_threshold']);
            $server_validator->checkInterval($clean['check_interval']);
            $server_validator->sslCertExpiryDays($clean['ssl_cert_expiry_days']);
        } catch (\InvalidArgumentException $ex) {
            $this->addMessage(psm_get_lang('servers', 'error_' . $ex->getMessage()), 'error');
            return $this->executeEdit();
        }

        // check for edit or add
        if ($this->server_id > 0) {
            // edit
            $this->db->save(
                PSM_DB_PREFIX . 'servers',
                $clean,
                array('server_id' => $this->server_id)
            );
            $this->addMessage(psm_get_lang('servers', 'updated'), 'success');
        } else {
            // add
            $clean['status'] = 'on';
            $this->server_id = $this->db->save(PSM_DB_PREFIX . 'servers', $clean);

            // server has been added, re-encrypt
            if (!empty($_POST['website_password'])) {
                $cleanWebsitePassword = array(
                    'website_password' => psm_password_encrypt(
                        strval($this->server_id) . psm_get_conf('password_encrypt_key'),
                        psm_POST('website_password')
                    ),
                );

                $this->db->save(
                    PSM_DB_PREFIX . 'servers',
                    $cleanWebsitePassword,
                    array('server_id' => $this->server_id)
                );
            }

            $this->addMessage(psm_get_lang('servers', 'inserted'), 'success');
        }

        // update users
        $user_idc = psm_POST('user_id', array());
        $user_idc_save = array();

        foreach ($user_idc as $user_id) {
            $user_idc_save[] = array(
                'user_id' => intval($user_id),
                'server_id' => intval($this->server_id),
            );
        }
        $this->db->delete(PSM_DB_PREFIX . 'users_servers', array('server_id' => $this->server_id));
        if (!empty($user_idc_save)) {
            // add all new users
            $this->db->insertMultiple(PSM_DB_PREFIX . 'users_servers', $user_idc_save);
        }

        // update notification targets
        $target_manager = new \psm\Util\Notify\TargetManager($this->db);
        $target_manager->setServerTargets($this->server_id, (array) psm_POST('target_id', array()));

        $back_to = isset($_GET['back_to']) ? $_GET['back_to'] : 'index';
        if ($back_to == 'view') {
            return $this->runAction('view');
        } else {
            return $this->runAction('index');
        }
    }

    /**
     * Toggle whether a monitor is visible on the public-facing status page.
     */
    protected function executeTogglePublic()
    {
        if ($this->server_id > 0) {
            $server = $this->getServers($this->server_id);
            if (!empty($server)) {
                $next = (isset($server['public']) && $server['public'] === 'yes') ? 'no' : 'yes';
                $this->db->save(
                    PSM_DB_PREFIX . 'servers',
                    array('public' => $next),
                    array('server_id' => $this->server_id)
                );
                $this->addMessage(psm_get_lang('servers', 'updated'), 'success');
            }
        }
        return $this->runAction('index');
    }

    /**
     * Toggle whether monitoring is active or paused for a single monitor.
     */
    protected function executeToggleActive()
    {
        if ($this->server_id > 0) {
            $server = $this->getServers($this->server_id);
            if (!empty($server)) {
                $next = (isset($server['active']) && $server['active'] === 'yes') ? 'no' : 'yes';
                $this->db->save(
                    PSM_DB_PREFIX . 'servers',
                    array('active' => $next),
                    array('server_id' => $this->server_id)
                );
                $this->addMessage(
                    $next === 'yes'
                        ? 'Monitoring resumed for <b>' . htmlspecialchars($server['label'], ENT_QUOTES, 'UTF-8') . '</b>.'
                        : 'Monitoring paused for <b>' . htmlspecialchars($server['label'], ENT_QUOTES, 'UTF-8') . '</b>.',
                    'success'
                );
            }
        }
        return $this->runAction('index');
    }

    /**
     * XHR POST: Run an immediate check for a single monitor (permission-checked).
     */
    protected function executeCheck()
    {
        $id = (int) psm_GET('id', psm_POST('id', 0));
        if ($id <= 0) {
            return new \Symfony\Component\HttpFoundation\JsonResponse(array('ok' => false, 'error' => 'Invalid monitor ID.'));
        }
        $server = $this->getServers($id);
        if (empty($server)) {
            return new \Symfony\Component\HttpFoundation\JsonResponse(array('ok' => false, 'error' => 'Monitor not found or access denied.'), 404);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $updater = new \psm\Util\Server\Updater\StatusUpdater($this->db);
        $notifier = new \psm\Util\Server\Updater\StatusNotifier($this->db);
        $status_old = ($server['status'] === 'on');
        $status_new = $updater->update($id, 1);
        $notifier->notify($id, $status_old, $status_new);
        if ($notifier->combine) {
            $notifier->notifyCombined();
        }
        $archive = new \psm\Util\Server\ArchiveManager($this->db);
        $archive->archive($id);
        $archive->cleanup($id);

        $fresh = $this->getServers($id);
        $formatted = $this->formatServer($fresh);
        $cls = $formatted['status'] === 'on' ? 'is-up' : ($formatted['status'] === 'warning' ? 'is-warn' : 'is-down');
        return new \Symfony\Component\HttpFoundation\JsonResponse(array(
            'ok' => true,
            'server_id' => $id,
            'label' => $fresh['label'],
            'status' => $formatted['status'],
            'status_class' => $cls,
            'rtime_ms' => (int) round(((float) $fresh['rtime']) * 1000),
            'last_check_nice' => $formatted['last_check'],
            'ssl_cert_days' => $formatted['ssl_cert_days'],
            'error' => (string) ($fresh['error'] ?? ''),
        ));
    }

    /**
     * POST: Execute bulk admin actions across selected monitors.
     */
    protected function executeBulk()
    {
        if (empty($_POST)) {
            return $this->runAction('index');
        }
        $action = (string) psm_POST('bulk_action', '');
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) psm_POST('server_ids', array())))));
        if (empty($ids)) {
            $this->addMessage('Select at least one monitor first.', 'warning');
            return $this->runAction('index');
        }

        $count = 0;
        switch ($action) {
            case 'resume':
            case 'pause':
                $val = $action === 'resume' ? 'yes' : 'no';
                foreach ($ids as $id) {
                    $this->db->save(PSM_DB_PREFIX . 'servers', array('active' => $val), array('server_id' => $id));
                    $count++;
                }
                $this->addMessage(($action === 'resume' ? 'Resumed' : 'Paused') . " {$count} monitor(s).", 'success');
                break;

            case 'public':
            case 'private':
                $val = $action === 'public' ? 'yes' : 'no';
                foreach ($ids as $id) {
                    $this->db->save(PSM_DB_PREFIX . 'servers', array('public' => $val), array('server_id' => $id));
                    $count++;
                }
                $this->addMessage('Set visibility to ' . ($val === 'yes' ? 'Public' : 'Hidden') . " for {$count} monitor(s).", 'success');
                break;

            case 'check':
                $updater = new \psm\Util\Server\Updater\StatusUpdater($this->db);
                $notifier = new \psm\Util\Server\Updater\StatusNotifier($this->db);
                foreach ($ids as $id) {
                    $srv = $this->getServers($id);
                    if (empty($srv)) {
                        continue;
                    }
                    $old = ($srv['status'] === 'on');
                    $new = $updater->update($id);
                    $notifier->notify($id, $old, $new);
                    $count++;
                }
                if ($notifier->combine) {
                    $notifier->notifyCombined();
                }
                $this->addMessage("Checked {$count} monitor(s).", 'success');
                break;

            case 'delete':
                foreach ($ids as $id) {
                    $res = $this->db->delete(PSM_DB_PREFIX . 'servers', array('server_id' => $id));
                    if ($res === 1) {
                        $this->db->delete(PSM_DB_PREFIX . 'log', array('server_id' => $id));
                        $this->db->delete(PSM_DB_PREFIX . 'users_servers', array('server_id' => $id));
                        $this->db->delete(PSM_DB_PREFIX . 'servers_uptime', array('server_id' => $id));
                        $this->db->delete(PSM_DB_PREFIX . 'servers_history', array('server_id' => $id));
                        $this->db->delete(PSM_DB_PREFIX . 'servers_targets', array('server_id' => $id));
                        $count++;
                    }
                }
                $this->addMessage("Deleted {$count} monitor(s).", 'success');
                break;

            default:
                $this->addMessage('Unknown bulk action.', 'error');
                break;
        }
        return $this->runAction('index');
    }

    /**
     * Executes the deletion of one of the servers
     */
    protected function executeDelete()
    {
        if (isset($_GET['id'])) {
            $id = intval($_GET['id']);
            // do delete
            $res = $this->db->delete(PSM_DB_PREFIX . 'servers', array('server_id' => $id));

            if ($res === 1) {
                $this->db->delete(PSM_DB_PREFIX . 'log', array('server_id' => $id));
                $this->db->delete(PSM_DB_PREFIX . 'users_servers', array('server_id' => $id));
                $this->db->delete(PSM_DB_PREFIX . 'servers_uptime', array('server_id' => $id));
                $this->db->delete(PSM_DB_PREFIX . 'servers_history', array('server_id' => $id));
                $this->db->delete(PSM_DB_PREFIX . 'servers_targets', array('server_id' => $id));
            }
            $this->addMessage(psm_get_lang('servers', 'deleted'), 'success');
        }
        return $this->runAction('index');
    }

    /**
     * Prepare the view template
     */
    protected function executeView()
    {
        if ($this->server_id == 0) {
            return $this->runAction('index');
        }
        $server = $this->getServers($this->server_id);

        if (empty($server)) {
            return $this->runAction('index');
        }

        $tpl_data = $this->getLabels();
        $tpl_data = array_merge($tpl_data, $this->formatServer($server));

        // create history HTML
        $history = new \psm\Util\Server\HistoryGraph($this->db, $this->twig);
        $tpl_data['html_history'] = $history->createHTML($this->server_id);

        $target_manager = new \psm\Util\Notify\TargetManager($this->db);
        $tpl_data['server_targets'] = array();
        foreach ($target_manager->all() as $t) {
            if (in_array((int) $t['target_id'], $target_manager->serverTargetIds($this->server_id))) {
                $tpl_data['server_targets'][] = $t;
            }
        }
        $tpl_data['email_enabled'] = (bool) psm_get_conf('email_status');
        $tpl_data['csrf_server_token'] = hash_hmac('sha256', 'server', (string) $this->getUser()->getSession()->get('csrf_token2'));

        $sidebar = new \psm\Util\Module\Sidebar($this->twig);
        $this->setSidebar($sidebar);

        // check which module the user came from, and add a link accordingly
        $back_to = isset($_GET['back_to']) && ($_GET['back_to'] == 'server_status' || $_GET['back_to'] == 'user') ?
            $_GET['back_to'] : 'server';
        $sidebar->addButton(
            'go_back',
            psm_get_lang('system', 'go_back'),
            psm_build_url(array('mod' => $back_to)),
            'angle-left',
            'link',
            psm_get_lang('system', 'go_back')
        );

        // add edit/delete buttons for admins
        if ($this->getUser()->getUserLevel() == PSM_USER_ADMIN) {
            $tpl_data['has_admin_actions'] = true;
            $tpl_data['url_edit'] = psm_build_url(
                array('mod' => 'server', 'action' => 'edit', 'id' => $this->server_id, 'back_to' => 'view')
            );

            $modal = new \psm\Util\Module\Modal($this->twig, 'delete', \psm\Util\Module\Modal::MODAL_TYPE_DANGER);
            $this->addModal($modal);
            $modal->setTitle(psm_get_lang('servers', 'delete_title'));
            $modal->setMessage(psm_get_lang('servers', 'delete_message'));
            $modal->setOKButtonLabel(psm_get_lang('system', 'delete'));

            $sidebar->addButton(
                'edit',
                psm_get_lang('system', 'edit'),
                psm_build_url(
                    array('mod' => 'server', 'action' => 'edit', 'id' => $this->server_id, 'back_to' => 'view')
                ),
                'edit',
                'primary',
                psm_get_lang('system', 'edit')
            );
        }

        // add all available servers to the menu
        $servers = $this->getServers();
        $tpl_data['options'] = array();
        foreach ($servers as $i => $server_available) {
            $tpl_data['options'][] = array(
                'class_active' => ($server_available['server_id'] == $this->server_id) ? 'active' : '',
                'url' => psm_build_url(
                    array('mod' => 'server', 'action' => 'view', 'id' => $server_available['server_id'])
                ),
                'label' => $server_available['label'],
            );
        }
                
        $tpl_data['last_output_truncated'] = (string) ($tpl_data['last_output'] ?? '');
        $tpl_data['last_error_output_truncated'] = (string) ($tpl_data['last_error_output'] ?? '');

        if (strlen((string) ($tpl_data['last_output'] ?? '')) > 255) {
            $tpl_data['last_output_truncated'] = substr((string) $tpl_data['last_output'], 0, 255) . '...';
        }

        if (strlen((string) ($tpl_data['last_error_output'] ?? '')) > 255) {
            $tpl_data['last_error_output_truncated'] = substr((string) $tpl_data['last_error_output'], 0, 255) . '...';
        }
                
        return $this->twig->render('module/server/server/view.tpl.html', $tpl_data);
    }

    protected function getLabels()
    {
        return array(
            'label_label' => psm_get_lang('servers', 'label'),
            'label_status' => psm_get_lang('servers', 'status'),
            'label_domain' => psm_get_lang('servers', 'domain'),
            'label_timeout' => psm_get_lang('servers', 'timeout'),
            'label_timeout_description' => psm_get_lang('servers', 'timeout_description'),
            'label_check_interval' => psm_get_lang('servers', 'check_interval'),
            'label_check_interval_description' => psm_get_lang('servers', 'check_interval_description'),
            'label_authentication_settings' => psm_get_lang('servers', 'authentication_settings'),
            'label_optional' => psm_get_lang('servers', 'optional'),
            'label_website_username' => psm_get_lang('servers', 'website_username'),
            'label_website_username_description' => psm_get_lang('servers', 'website_username_description'),
            'label_website_password' => psm_get_lang('servers', 'website_password'),
            'label_website_password_description' => psm_get_lang('servers', 'website_password_description'),
            'label_fieldset_monitoring' => psm_get_lang('servers', 'fieldset_monitoring'),
            'label_fieldset_permissions' => psm_get_lang('servers', 'fieldset_permissions'),
            'label_permissions' => psm_get_lang('servers', 'permissions'),
            'label_port' => psm_get_lang('servers', 'port'),
            'label_custom_port' => psm_get_lang('servers', 'custom_port'),
            'label_popular_ports' => psm_get_lang('servers', 'popular_ports'),
            'label_request_method' => psm_get_lang('servers', 'request_method'),
            'label_custom_request_method' => psm_get_lang('servers', 'custom_request_method'),
            'label_popular_request_methods' => psm_get_lang('servers', 'popular_request_methods'),
            'label_post_field' => psm_get_lang('servers', 'post_field'),
            'label_post_field_description' => psm_get_lang('servers', 'post_field_description'),
            'label_none' => psm_get_lang('system', 'none'),
            'label_please_select' => psm_get_lang('servers', 'please_select'),
            'label_type' => psm_get_lang('servers', 'type'),
            'label_website' => psm_get_lang('servers', 'type_website'),
            'label_service' => psm_get_lang('servers', 'type_service'),
            'label_ping' => psm_get_lang('servers', 'type_ping'),
            'label_pattern' => psm_get_lang('servers', 'pattern'),
            'label_pattern_description' => psm_get_lang('servers', 'pattern_description'),
            'label_pattern_online' => psm_get_lang('servers', 'pattern_online'),
            'label_pattern_online_description' => psm_get_lang('servers', 'pattern_online_description'),
            'label_redirect_check' => psm_get_lang('servers', 'redirect_check'),
            'label_redirect_check_description' => psm_get_lang('servers', 'redirect_check_description'),
            'label_allow_http_status' => psm_get_lang('servers', 'allow_http_status'),
            'label_allow_http_status_description' => psm_get_lang('servers', 'allow_http_status_description'),
            'label_header_name' => psm_get_lang('servers', 'header_name'),
            'label_header_value' => psm_get_lang('servers', 'header_value'),
            'label_header_name_description' => psm_get_lang('servers', 'header_name_description'),
            'label_header_value_description' => psm_get_lang('servers', 'header_value_description'),
            'label_last_check' => psm_get_lang('servers', 'last_check'),
            'label_rtime' => psm_get_lang('servers', 'latency'),
            'label_last_online' => psm_get_lang('servers', 'last_online'),
            'label_last_offline' => psm_get_lang('servers', 'last_offline'),
            'label_last_output' => psm_get_lang('servers', 'last_output'),
            'label_last_error' => psm_get_lang('servers', 'last_error'),
            'label_last_error_output' => psm_get_lang('servers', 'last_error_output'),
            'label_monitoring' => psm_get_lang('servers', 'monitoring'),
            'label_public' => psm_get_lang('servers', 'public'),
            'label_public_description' => psm_get_lang('servers', 'public_description'),
            'label_public_badge' => psm_get_lang('servers', 'public_badge'),
            'label_private_badge' => psm_get_lang('servers', 'private_badge'),
            'label_email' => psm_get_lang('servers', 'email'),
            'label_send_email' => psm_get_lang('servers', 'send_email'),
            'label_users' => psm_get_lang('servers', 'users'),
            'label_warning_threshold' => psm_get_lang('servers', 'warning_threshold'),
            'label_warning_threshold_description' => psm_get_lang('servers', 'warning_threshold_description'),
            'label_ssl_cert_expiry_days' => psm_get_lang('servers', 'ssl_cert_expiry_days'),
            'label_ssl_cert_expiry_days_description' => psm_get_lang('servers', 'ssl_cert_expiry_days_description'),
            'label_action' => psm_get_lang('system', 'action'),
            'label_save' => psm_get_lang('system', 'save'),
            'label_go_back' => psm_get_lang('system', 'go_back'),
            'label_edit' => psm_get_lang('system', 'edit'),
            'label_delete' => psm_get_lang('system', 'delete'),
            'label_view' => psm_get_lang('system', 'view'),
            'label_yes' => psm_get_lang('system', 'yes'),
            'label_no' => psm_get_lang('system', 'no'),
            'label_add_new' => psm_get_lang('system', 'add_new'),
            'label_seconds' => psm_get_lang('config', 'seconds'),
            'label_minutes' => psm_get_lang('config', 'minutes'),
            'label_online' => psm_get_lang('servers', 'online'),
            'label_offline' => psm_get_lang('servers', 'offline'),
            'label_ok' => psm_get_lang('system', 'ok'),
            'label_bad' => psm_get_lang('system', 'bad'),
            'default_value_timeout' => PSM_CURL_TIMEOUT,
            'default_value_check_interval' => 1,
            'label_settings' => psm_get_lang('system', 'settings'),
            'label_output' => psm_get_lang('servers', 'output'),
            'label_search' => psm_get_lang('system', 'search'),
        );
    }

    /**
     * Get all user ids for a server
     * @param int $server_id
     * @return array with ids only
     */
    protected function getServerUsers($server_id)
    {
        $users = $this->db->select(
            PSM_DB_PREFIX . 'users_servers',
            array('server_id' => $server_id),
            array('user_id')
        );
        $result = array();
        foreach ($users as $user) {
            $result[] = $user['user_id'];
        }
        return $result;
    }
}
