<?php
/**
 * Front-end account: sign up and sign in without WooCommerce.
 *
 * Enabled by the "frontend_registration" setting. New accounts receive the
 * `sciflow_inscrito` role (may submit abstracts). Submission does not
 * depend on payment: congress registration is checked manually later by the
 * editor (see SciFlow_Editor_Actions::set_registered_authors()).
 */

if (!defined('ABSPATH')) {
    exit;
}

class SciFlow_Account
{
    const NONCE = 'sciflow_account';

    public function __construct()
    {
        add_action('wp_ajax_nopriv_sciflow_login', array($this, 'handle_login'));
        add_action('wp_ajax_nopriv_sciflow_register', array($this, 'handle_register'));
        add_action('wp_ajax_sciflow_login', array($this, 'handle_already_logged_in'));
        add_action('wp_ajax_sciflow_register', array($this, 'handle_already_logged_in'));
        add_action('wp_ajax_sciflow_update_profile', array($this, 'handle_update_profile'));

        // WordPress' own e-mails (password reset, reviewer invitation) use the
        // SciFlow sender instead of the generic wordpress@domain address.
        if (self::enabled()) {
            add_filter('wp_mail_from', function ($from) {
                return 0 === strpos((string) $from, 'wordpress@') ? SciFlow_Email::get_from_address() : $from;
            });
            add_filter('wp_mail_from_name', function ($name) {
                return 'WordPress' === $name ? SciFlow_Email::get_from_name() : $name;
            });
        }
    }

    /**
     * Whether front-end registration is enabled.
     */
    public static function enabled()
    {
        return SciFlow_Profile::flag('frontend_registration');
    }

    /**
     * Where a user goes after signing in.
     *
     * @param WP_User $user
     */
    public static function redirect_for($user)
    {
        if ($user && user_can($user, 'manage_sciflow') && SciFlow_Pages::exists('editor_dashboard')) {
            return SciFlow_Pages::url('editor_dashboard');
        }
        if ($user && user_can($user, 'sciflow_review') && SciFlow_Pages::exists('reviewer_dashboard')) {
            return SciFlow_Pages::url('reviewer_dashboard');
        }
        return SciFlow_Pages::url('author_dashboard');
    }

    /**
     * Validate a same-site redirect target sent by the form.
     */
    private function requested_redirect($fallback)
    {
        $target = isset($_POST['redirect_to']) ? esc_url_raw(wp_unslash($_POST['redirect_to'])) : '';
        if ($target && wp_validate_redirect($target, false)) {
            return $target;
        }
        return $fallback;
    }

    public function handle_already_logged_in()
    {
        wp_send_json_success(array(
            'message'  => __('Você já está conectado.', 'sciflow-wp'),
            'redirect' => self::redirect_for(wp_get_current_user()),
        ));
    }

    /**
     * Sign in with e-mail (or username) and password.
     */
    public function handle_login()
    {
        if (!check_ajax_referer(self::NONCE, 'nonce', false)) {
            wp_send_json_error(array('message' => __('Sessão expirada. Recarregue a página.', 'sciflow-wp')));
        }
        if (!SciFlow_Security::rate_limit('login', 10, 600)) {
            wp_send_json_error(array('message' => __('Muitas tentativas. Aguarde alguns minutos e tente novamente.', 'sciflow-wp')));
        }

        $login = sanitize_text_field(wp_unslash($_POST['login'] ?? ''));
        $password = (string) wp_unslash($_POST['password'] ?? '');
        if ('' === $login || '' === $password) {
            wp_send_json_error(array('message' => __('Informe e-mail e senha.', 'sciflow-wp')));
        }

        if (is_email($login)) {
            $by_email = get_user_by('email', $login);
            if ($by_email) {
                $login = $by_email->user_login;
            }
        }

        $user = wp_signon(array(
            'user_login'    => $login,
            'user_password' => $password,
            'remember'      => !empty($_POST['remember']),
        ), is_ssl());

        if (is_wp_error($user)) {
            wp_send_json_error(array('message' => __('E-mail ou senha incorretos.', 'sciflow-wp')));
        }

        wp_send_json_success(array(
            'message'  => __('Conectado. Redirecionando...', 'sciflow-wp'),
            'redirect' => $this->requested_redirect(self::redirect_for($user)),
        ));
    }

    /**
     * Create an account and sign in.
     */
    public function handle_register()
    {
        if (!check_ajax_referer(self::NONCE, 'nonce', false)) {
            wp_send_json_error(array('message' => __('Sessão expirada. Recarregue a página.', 'sciflow-wp')));
        }
        if (!self::enabled()) {
            wp_send_json_error(array('message' => __('O cadastro está desativado.', 'sciflow-wp')));
        }
        // Honeypot: real people never fill this field.
        if (!empty($_POST['website'])) {
            wp_send_json_error(array('message' => __('Não foi possível concluir o cadastro.', 'sciflow-wp')));
        }
        if (!SciFlow_Security::rate_limit('register', 5, 3600)) {
            wp_send_json_error(array('message' => __('Muitas tentativas. Aguarde alguns minutos e tente novamente.', 'sciflow-wp')));
        }

        $name        = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        $email       = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $password    = (string) wp_unslash($_POST['password'] ?? '');
        $institution = sanitize_text_field(wp_unslash($_POST['institution'] ?? ''));
        $country     = sanitize_text_field(wp_unslash($_POST['country'] ?? ''));

        if ('' === $name || '' === $institution || '' === $country) {
            wp_send_json_error(array('message' => __('Preencha todos os campos obrigatórios.', 'sciflow-wp')));
        }
        if (!is_email($email)) {
            wp_send_json_error(array('message' => __('Informe um e-mail válido.', 'sciflow-wp')));
        }
        if (email_exists($email)) {
            wp_send_json_error(array('message' => __('Já existe uma conta com este e-mail. Use "Entrar" ou recupere a senha.', 'sciflow-wp')));
        }
        if (mb_strlen($password) < 8) {
            wp_send_json_error(array('message' => __('A senha deve ter pelo menos 8 caracteres.', 'sciflow-wp')));
        }
        if (empty($_POST['privacy'])) {
            wp_send_json_error(array('message' => __('É preciso aceitar a política de privacidade.', 'sciflow-wp')));
        }

        $login = sanitize_user(current(explode('@', $email)), true);
        if ('' === $login || username_exists($login)) {
            $login = sanitize_user(str_replace(array('@', '.'), '-', $email), true);
        }
        $base = $login;
        $n = 1;
        while (username_exists($login)) {
            $login = $base . '-' . (++$n);
        }

        $parts = preg_split('/\s+/', $name, 2);
        $user_id = wp_insert_user(array(
            'user_login'   => $login,
            'user_email'   => $email,
            'user_pass'    => $password,
            'display_name' => $name,
            'nickname'     => $name,
            'first_name'   => $parts[0],
            'last_name'    => isset($parts[1]) ? $parts[1] : '',
            'role'         => 'sciflow_inscrito',
        ));

        if (is_wp_error($user_id)) {
            wp_send_json_error(array('message' => $user_id->get_error_message()));
        }

        update_user_meta($user_id, 'sciflow_institution', $institution);
        update_user_meta($user_id, 'sciflow_country', $country);
        update_user_meta($user_id, 'sciflow_privacy_accepted', current_time('mysql'));
        $locale = SciFlow_I18n::normalize(sanitize_text_field(wp_unslash($_POST['locale'] ?? '')));
        if ($locale) {
            update_user_meta($user_id, 'locale', $locale);
            update_user_meta($user_id, SciFlow_I18n::META, $locale);
        }

        wp_set_current_user($user_id);
        wp_set_auth_cookie($user_id, true, is_ssl());

        $status = SciFlow_Account_Approval::on_registered($user_id);

        /**
         * Fires after a front-end account is created.
         *
         * @param int    $user_id
         * @param string $status approved | pending
         */
        do_action('sciflow_account_created', $user_id, $status);

        if ('pending' === $status) {
            wp_send_json_success(array(
                'message'  => __('Conta criada! A organização vai confirmar sua associação e você receberá um e-mail quando o envio for liberado.', 'sciflow-wp'),
                'redirect' => SciFlow_Pages::url('author_dashboard'),
            ));
        }

        wp_send_json_success(array(
            'message'  => __('Conta criada! Redirecionando...', 'sciflow-wp'),
            'redirect' => $this->requested_redirect(SciFlow_Pages::url('submission')),
        ));
    }

    /**
     * Update the signed-in user's profile (name, institution, country).
     */
    public function handle_update_profile()
    {
        if (!check_ajax_referer('sciflow_nonce', 'nonce', false)) {
            wp_send_json_error(array('message' => __('Sessão expirada. Recarregue a página.', 'sciflow-wp')));
        }
        $user_id = get_current_user_id();
        if (!$user_id) {
            wp_send_json_error(array('message' => __('Você precisa estar logado.', 'sciflow-wp')));
        }
        $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        if ('' !== $name) {
            wp_update_user(array('ID' => $user_id, 'display_name' => $name, 'nickname' => $name));
        }
        foreach (array('institution', 'country') as $field) {
            if (isset($_POST[$field])) {
                update_user_meta($user_id, 'sciflow_' . $field, sanitize_text_field(wp_unslash($_POST[$field])));
            }
        }
        wp_send_json_success(array('message' => __('Perfil atualizado.', 'sciflow-wp')));
    }
}
