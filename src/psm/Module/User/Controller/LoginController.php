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
 * @since       phpservermon 3.0.0
 **/

namespace psm\Module\User\Controller;

use psm\Module\AbstractController;
use psm\Service\Database;

class LoginController extends AbstractController
{

    public function __construct(Database $db, \Twig\Environment $twig)
    {
        parent::__construct($db, $twig);

        $this->setMinUserLevelRequired(PSM_USER_ANONYMOUS);

        $this->setActions(array(
            'login', 'forgot', 'reset',
        ), 'login');

        $this->addMenu(false);
    }

    protected function executeLogin()
    {
        if ($this->getUser()->isUserLoggedIn()) {
            header('Location: ' . psm_build_url());
            die();
        }
        if (isset($_POST['user_name']) && isset($_POST['user_password'])) {
            if ($this->isRateLimited('login', 5, 900)) {
                $this->addMessage('Too many failed login attempts. Please wait 15 minutes and try again.', 'error');
            } else {
                $rememberme = (isset($_POST['user_rememberme'])) ? true : false;
                $result = $this->getUser()->loginWithPostData(
                    (string) $_POST['user_name'],
                    (string) $_POST['user_password'],
                    $rememberme
                );

                if ($result) {
                    $this->clearAttempts('login');
                    // success login, redirect
                    $target = (empty($_SERVER["QUERY_STRING"]) || psm_GET('mod') === 'user_login')
                        ? null
                        : $_SERVER["QUERY_STRING"];
                    header('Location: ' . psm_build_url($target));
                    die();
                } else {
                    $this->recordAttempt('login', 900);
                    $this->addMessage(psm_get_lang('login', 'error_login_incorrect'), 'error');
                }
            }
        }

        $tpl_data = array(
            'title_sign_in' => psm_get_lang('login', 'title_sign_in'),
            'label_username' => psm_get_lang('login', 'username'),
            'label_password' => psm_get_lang('login', 'password'),
            'label_remember_me' => psm_get_lang('login', 'remember_me'),
            'label_login' => psm_get_lang('login', 'login'),
            'label_password_forgot' => psm_get_lang('login', 'password_forgot'),
            'value_user_name' => (isset($_POST['user_name'])) ? $_POST['user_name'] : '',
            'value_rememberme' => (isset($rememberme) && $rememberme) ? 'checked="checked"' : '',
        );

        return $this->twig->render('module/user/login/login.tpl.html', $tpl_data);
    }

    /**
     * Show/process the password forgot form (before the mail)
     *
     * @return string
     */
    protected function executeForgot()
    {
        if (isset($_POST['user_name'])) {
            if (!$this->isRateLimited('forgot', 3, 900)) {
                $this->recordAttempt('forgot', 900);
                $user = $this->getUser()->getUserByUsername((string) $_POST['user_name']);

                if (!empty($user)) {
                    $token = $this->getUser()->generatePasswordResetToken($user->user_id);
                    // we have a token, send it along
                    $this->sendPasswordForgotMail(
                        $user->user_id,
                        $user->email,
                        $token
                    );
                }
            }

            $this->addMessage(psm_get_lang('login', 'success_password_forgot'), 'success');
            return $this->executeLogin();
        }

        $tpl_data = array(
            'title_forgot' => psm_get_lang('login', 'title_forgot'),
            'label_username' => psm_get_lang('login', 'username'),
            'label_submit' => psm_get_lang('login', 'submit'),
            'label_go_back' => psm_get_lang('system', 'go_back'),
        );
        return $this->twig->render('module/user/login/forgot.tpl.html', $tpl_data);
    }

    /**
     * Show/process the password reset form (after the mail)
     */
    protected function executeReset()
    {
        $service_user = $this->getUser();
        $user_id = (isset($_GET['user_id'])) ? intval($_GET['user_id']) : 0;
        $token = (isset($_GET['token'])) ? $_GET['token'] : '';

        if (!$service_user->verifyPasswordResetToken($user_id, $token)) {
            $this->addMessage(psm_get_lang('login', 'error_reset_invalid_link'), 'error');
            return $this->executeLogin();
        }

        if (!empty($_POST['user_password_new']) && !empty($_POST['user_password_repeat'])) {
            if ($_POST['user_password_new'] !== $_POST['user_password_repeat']) {
                $this->addMessage(psm_get_lang('login', 'error_login_passwords_nomatch'), 'error');
            } else {
                $result = $service_user->changePassword($user_id, $_POST['user_password_new']);

                if ($result) {
                    $this->addMessage(psm_get_lang('login', 'success_password_reset'), 'success');
                    return $this->executeLogin();
                } else {
                    $this->addMessage(psm_get_lang('login', 'error_login_incorrect'), 'error');
                }
            }
        }
        $user = $service_user->getUser($user_id);

        $tpl_data = array(
            'title_reset' => psm_get_lang('login', 'title_reset'),
            'label_username' => psm_get_lang('login', 'username'),
            'label_password' => psm_get_lang('login', 'password'),
            'label_password_repeat' => psm_get_lang('login', 'password_repeat'),
            'label_reset' => psm_get_lang('login', 'password_reset'),
            'label_go_back' => psm_get_lang('system', 'go_back'),
            'value_user_name' => $user->user_name,
            'url_reset_action' => psm_build_url(array(
                'mod' => 'user_login',
                'action' => 'reset',
                'user_id' => $user_id,
                'token' => $token,
            )),
        );
        return $this->twig->render('module/user/login/reset.tpl.html', $tpl_data);
    }

    /**
     * Sends the password-reset-email.
     * @param int $user_id
     * @param string $user_email
     * @param string $user_password_reset_hash
     */
    protected function sendPasswordForgotMail($user_id, $user_email, $user_password_reset_hash)
    {
        $url = psm_build_url(array(
            'mod' => 'user_login',
            'action' => 'reset',
            'user_id' => $user_id,
            'token' => $user_password_reset_hash,
        ), true, false);
        $siteTitle = psm_site_title();
        $rawSubject = psm_get_lang('login', 'password_reset_email_subject');
        $bodyHtml = '<p style="margin:0 0 12px;">A password reset was requested for your account on <strong>'
            . htmlspecialchars($siteTitle, ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
            . '<p style="margin:0;">Click the button below to choose a new password. '
            . 'This link expires in 1 hour. If you did not request this, you can safely ignore this email.</p>';
        $bodyText = "A password reset was requested for your account on {$siteTitle}.\n"
            . "Open the link below within 1 hour to choose a new password:\n{$url}\n\n"
            . "If you did not request this, you can safely ignore this email.";

        list($subject, $html, $text) = \psm\Util\Notify\EmailRenderer::renderSystemNotice(
            $rawSubject,
            'Reset your password',
            $bodyHtml,
            $bodyText,
            'Reset Password',
            $url
        );

        $mail = psm_build_mail();
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html;
        $mail->AltBody = $text;
        $mail->AddAddress($user_email);
        $mail->Send();
    }

    /**
     * Client IP for rate-limiting (Cloudflare header aware).
     * @return string
     */
    protected function rateLimitKey($scope)
    {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        return hash('sha256', $scope . ':' . (string) $ip);
    }

    /**
     * Load active rate-limit buckets from config, pruning expired entries.
     * @return array
     */
    protected function loadRateLimits()
    {
        $raw = (string) psm_get_conf('rate_limits', '{}');
        $map = json_decode($raw, true);
        if (!is_array($map)) {
            return array();
        }
        $now = time();
        foreach ($map as $k => $entry) {
            if (!is_array($entry) || empty($entry['expires']) || (int) $entry['expires'] <= $now) {
                unset($map[$k]);
            }
        }
        return $map;
    }

    /**
     * Persist rate-limit map while staying within config.value varchar(255).
     */
    protected function saveRateLimits(array $map)
    {
        uasort($map, function ($a, $b) {
            return ((int) ($b['expires'] ?? 0)) <=> ((int) ($a['expires'] ?? 0));
        });
        while (count($map) > 1 && strlen(json_encode($map)) > 250) {
            array_pop($map);
        }
        psm_update_conf('rate_limits', json_encode($map));
    }

    protected function isRateLimited($scope, $maxAttempts = 5, $windowSeconds = 900)
    {
        $map = $this->loadRateLimits();
        $key = $this->rateLimitKey($scope);
        return isset($map[$key]) && (int) ($map[$key]['count'] ?? 0) >= $maxAttempts;
    }

    protected function recordAttempt($scope, $windowSeconds = 900)
    {
        $map = $this->loadRateLimits();
        $key = $this->rateLimitKey($scope);
        $now = time();
        $count = isset($map[$key]) ? (int) ($map[$key]['count'] ?? 0) + 1 : 1;
        $map[$key] = array('count' => $count, 'expires' => $now + $windowSeconds);
        $this->saveRateLimits($map);
    }

    protected function clearAttempts($scope)
    {
        $map = $this->loadRateLimits();
        $key = $this->rateLimitKey($scope);
        if (isset($map[$key])) {
            unset($map[$key]);
            $this->saveRateLimits($map);
        }
    }
}
