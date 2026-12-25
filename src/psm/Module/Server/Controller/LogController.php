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
 * Log module. Displays Status, Targets, Email, and System log tabs with search.
 */
class LogController extends AbstractServerController
{
    public function __construct(Database $db, \Twig\Environment $twig)
    {
        parent::__construct($db, $twig);

        $this->setActions(array(
            'index', 'delete',
        ), 'index');
        $this->setMinUserLevelRequiredForAction(PSM_USER_ADMIN, array('delete'));
    }

    protected function executeIndex()
    {
        $this->twig->addGlobal('subtitle', psm_get_lang('menu', 'server_log'));
        $tpl_data = array(
            'label_status' => psm_get_lang('log', 'status'),
            'label_email' => psm_get_lang('log', 'email'),
            'label_title' => psm_get_lang('log', 'title'),
            'label_server' => psm_get_lang('servers', 'server'),
            'label_type' => psm_get_lang('log', 'type'),
            'label_message' => psm_get_lang('system', 'message'),
            'label_date' => psm_get_lang('system', 'date'),
            'label_users' => ucfirst(psm_get_lang('menu', 'user')),
            'label_no_logs' => psm_get_lang('log', 'no_logs'),
            'label_search' => psm_get_lang('system', 'search'),
            'tabs' => array(),
        );

        $sidebar = new \psm\Util\Module\Sidebar($this->twig);
        $this->setSidebar($sidebar);

        $isAdmin = ($this->getUser()->getUserLevel() == PSM_USER_ADMIN);
        if ($isAdmin) {
            $modal = new \psm\Util\Module\Modal($this->twig, 'delete', \psm\Util\Module\Modal::MODAL_TYPE_DANGER);
            $this->addModal($modal);
            $modal->setTitle(psm_get_lang('log', 'delete_title'));
            $modal->setMessage(psm_get_lang('log', 'delete_message'));
            $modal->setOKButtonLabel(psm_get_lang('system', 'delete'));

            $sidebar->addButton(
                'clear_logn',
                psm_get_lang('log', 'clear'),
                psm_build_url(array('mod' => 'server_log', 'action' => 'delete')),
                'trash',
                'danger',
                psm_get_lang('log', 'delete_title'),
                'delete'
            );
        }

        $target_types = \psm\Util\Notify\TargetTypes::all();
        $target_keys = array_keys($target_types);

        $tab_defs = array(
            array('id' => 'status', 'label' => psm_get_lang('log', 'status'), 'icon' => 'activity', 'types' => array('status'), 'has_users' => false, 'show_server' => true, 'show_channel' => false),
            array('id' => 'targets', 'label' => 'Targets', 'icon' => 'broadcast-pin', 'types' => $target_keys, 'has_users' => false, 'show_server' => true, 'show_channel' => true),
            array('id' => 'email', 'label' => psm_get_lang('log', 'email'), 'icon' => 'envelope', 'types' => array('email'), 'has_users' => true, 'show_server' => true, 'show_channel' => false),
        );
        if ($isAdmin) {
            $tab_defs[] = array('id' => 'system', 'label' => 'System', 'icon' => 'cpu', 'types' => array('system'), 'has_users' => false, 'show_server' => true, 'show_channel' => false);
        }

        foreach ($tab_defs as $def) {
            $records = $this->getEntries($def['types'], $def['id'] === 'system');
            $log_count = count($records);

            for ($x = 0; $x < $log_count; $x++) {
                $record = &$records[$x];
                $record['users'] = '';
                $record['user_list'] = '';
                if ((int) ($record['server_id'] ?? 0) === 0 || empty($record['label'])) {
                    $record['server'] = 'System';
                    $record['type_icon'] = 'cpu';
                    $record['type_title'] = 'System';
                } else {
                    $record['server'] = $record['label'];
                    $record['type_icon'] = ($record['server_type'] === 'website') ? 'globe2' : ($record['server_type'] === 'ping' ? 'broadcast' : 'plug');
                    $record['type_title'] = psm_get_lang('servers', 'type_' . $record['server_type']);
                }
                if (!empty($def['show_channel']) && isset($target_types[$record['type']])) {
                    $record['channel_label'] = $target_types[$record['type']]['label'];
                    $record['channel_icon'] = $target_types[$record['type']]['icon'];
                }
                $record['datetime_format'] = psm_date($record['datetime']);

                if ($def['has_users']) {
                    $users = $this->getLogUsers($record['log_id']);
                    if (!empty($users)) {
                        $names = array();
                        foreach ($users as $user) {
                            $names[] = htmlspecialchars((string) $user['name'], ENT_QUOTES, 'UTF-8');
                        }
                        $record['users'] = implode('<br/>', $names);
                        $record['user_list'] = implode('&nbsp;&bull; ', $names);
                    }
                }
            }
            unset($record);

            $tpl_data['tabs'][] = array(
                'id' => $def['id'],
                'label' => $def['label'],
                'icon' => $def['icon'],
                'has_users' => $def['has_users'],
                'show_server' => $def['show_server'],
                'show_channel' => $def['show_channel'],
                'no_logs' => ($log_count === 0),
                'tab_active' => ($def['id'] === 'status') ? 'active' : '',
                'entries' => $records,
            );
        }
        return $this->twig->render('module/server/log.tpl.html', $tpl_data);
    }

    protected function executeDelete()
    {
        if ($this->getUser()->getUserLevel() == PSM_USER_ADMIN) {
            $archiver = new \psm\Util\Server\Archiver\LogsArchiver($this->db);
            $archiver->cleanupall();
            $this->addMessage('All log entries cleared.', 'success');
        }
        return $this->runAction('index');
    }

    /**
     * Get log entries for one or more log types (up to 200 entries).
     *
     * @param string|string[] $types
     * @param bool $includeSystem Include server_id = 0 entries via LEFT JOIN
     * @return array
     */
    public function getEntries($types, $includeSystem = false)
    {
        $typeList = is_array($types) ? array_values($types) : array($types);
        if (empty($typeList)) {
            return array();
        }
        $placeholders = array();
        $params = array();
        foreach ($typeList as $i => $t) {
            $key = 't' . $i;
            $placeholders[] = ':' . $key;
            $params[$key] = (string) $t;
        }
        $inClause = implode(', ', $placeholders);

        $isAdmin = ($this->getUser()->getUserLevel() == PSM_USER_ADMIN);
        $joinType = ($includeSystem && $isAdmin) ? 'LEFT JOIN' : 'JOIN';
        $sql_join = '';
        if (!$isAdmin) {
            $sql_join = "JOIN `" . PSM_DB_PREFIX . "users_servers` AS `us` ON (
                `us`.`user_id`=" . (int) $this->getUser()->getUserId() . "
                AND `us`.`server_id`=`servers`.`server_id`
            )";
        }

        $entries = $this->db->execute(
            'SELECT ' .
                '`servers`.`label`, ' .
                '`servers`.`ip`, ' .
                '`servers`.`port`, ' .
                '`servers`.`type` AS server_type, ' .
                '`log`.`log_id`, ' .
                '`log`.`server_id`, ' .
                '`log`.`type`, ' .
                '`log`.`message`, ' .
                '`log`.`datetime` ' .
            'FROM `' . PSM_DB_PREFIX . 'log` AS `log` ' .
            "{$joinType} `" . PSM_DB_PREFIX . 'servers` AS `servers` ON (`servers`.`server_id`=`log`.`server_id`) ' .
            $sql_join .
            " WHERE `log`.`type` IN ({$inClause}) " .
            'ORDER BY `log`.`datetime` DESC, `log`.`log_id` DESC ' .
            'LIMIT 0,200',
            $params
        );
        return is_array($entries) ? $entries : array();
    }

    protected function getLogUsers($log_id)
    {
        return $this->db->query(
            "SELECT
                u.`user_id`,
                u.`name`
            FROM `" . PSM_DB_PREFIX . "log_users` AS lu
            LEFT JOIN `" . PSM_DB_PREFIX . "users` AS u ON lu.`user_id` = u.`user_id`
            WHERE lu.`log_id` = " . (int) $log_id . "
            ORDER BY u.`name` ASC"
        );
    }
}
