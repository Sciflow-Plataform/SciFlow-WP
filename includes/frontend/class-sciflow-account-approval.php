<?php
/**
 * Account approval: only validated people (e.g. active members of the
 * organising association) may submit abstracts.
 *
 * With `account_approval = manual`, accounts created on the site start as
 * "pending". They can sign in and follow the status, but the submission form
 * stays locked until an administrator or the editor approves them
 * (SciFlow → Cadastros, or the editor panel). E-mails in the member list
 * (`approved_emails`, pasted from a spreadsheet) are approved automatically.
 * Integrations can approve through the `sciflow_account_is_member` filter.
 *
 * Accounts without a status (created before the option was enabled, or by an
 * administrator) count as approved.
 */

if (!defined('ABSPATH')) {
    exit;
}

class SciFlow_Account_Approval
{
    const META = 'sciflow_account_status';

    public function __construct()
    {
        add_action('wp_ajax_sciflow_account_decision', array($this, 'handle_decision'));
        add_action('admin_post_sciflow_account_decision', array($this, 'handle_admin_decision'));
        add_action('admin_post_sciflow_save_member_list', array($this, 'handle_save_member_list'));
        add_action('admin_menu', array($this, 'admin_menu'), 20);
        add_filter('manage_users_columns', array($this, 'users_column'));
        add_filter('manage_users_custom_column', array($this, 'users_column_value'), 10, 3);
    }

    // ─── State ───

    /**
     * Whether manual approval is on.
     */
    public static function enabled()
    {
        return 'manual' === SciFlow_Settings::get('account_approval', 'open');
    }

    /**
     * Status of an account: approved | pending | rejected.
     */
    public static function status($user_id)
    {
        $status = (string) get_user_meta((int) $user_id, self::META, true);
        return in_array($status, array('pending', 'rejected'), true) ? $status : 'approved';
    }

    /**
     * Status labels.
     */
    public static function labels()
    {
        return array(
            'pending'  => __('Aguardando aprovação', 'sciflow-wp'),
            'approved' => __('Aprovado', 'sciflow-wp'),
            'rejected' => __('Não aprovado', 'sciflow-wp'),
        );
    }

    /**
     * Whether a user may start new submissions.
     */
    public static function can_submit($user_id = 0)
    {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        if (!$user_id) {
            return false;
        }
        if (!self::enabled()) {
            return true;
        }
        if (user_can($user_id, 'manage_sciflow') || user_can($user_id, 'sciflow_review')) {
            return true;
        }
        return 'approved' === self::status($user_id);
    }

    /**
     * Explanation shown when a user cannot submit yet.
     */
    public static function locked_message($user_id)
    {
        if ('rejected' === self::status($user_id)) {
            return __('Seu cadastro não foi aprovado para submeter resumos. Se você é associado ativo, fale com a organização.', 'sciflow-wp');
        }
        return __('Seu cadastro está aguardando aprovação. A submissão é exclusiva para associados ativos; você receberá um e-mail assim que o envio for liberado.', 'sciflow-wp');
    }

    /**
     * E-mails of the member list (lower case).
     *
     * @return string[]
     */
    public static function member_emails()
    {
        $raw = strtolower((string) SciFlow_Settings::get('approved_emails', ''));
        preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/', $raw, $m);
        return array_values(array_unique($m[0]));
    }

    /**
     * Whether an e-mail belongs to an approved member.
     */
    public static function is_member($email, $user_id = 0)
    {
        $email = strtolower(trim((string) $email));
        $listed = '' !== $email && in_array($email, self::member_emails(), true);

        /**
         * Decide whether an e-mail belongs to an active member (for an
         * integration with the association's system).
         *
         * @param bool   $listed  In the pasted member list.
         * @param string $email
         * @param int    $user_id
         */
        return (bool) apply_filters('sciflow_account_is_member', $listed, $email, (int) $user_id);
    }

    /**
     * Accounts with a given status (newest first).
     *
     * @return WP_User[]
     */
    public static function users($status = 'pending', $limit = -1)
    {
        return get_users(array(
            'meta_key'   => self::META,
            'meta_value' => $status,
            'orderby'    => 'registered',
            'order'      => 'DESC',
            'number'     => $limit,
        ));
    }

    public static function pending_count()
    {
        return count(get_users(array('meta_key' => self::META, 'meta_value' => 'pending', 'fields' => 'ID')));
    }

    // ─── Transitions ───

    /**
     * Called right after a front-end account is created.
     *
     * @return string Resulting status.
     */
    public static function on_registered($user_id)
    {
        if (!self::enabled()) {
            return 'approved';
        }
        $user = get_userdata($user_id);
        if ($user && self::is_member($user->user_email, $user_id)) {
            update_user_meta($user_id, self::META, 'approved');
            update_user_meta($user_id, 'sciflow_account_decided_at', current_time('mysql'));
            update_user_meta($user_id, 'sciflow_account_decided_by', 'list');
            return 'approved';
        }
        update_user_meta($user_id, self::META, 'pending');
        $email = new SciFlow_Email();
        $email->send_account_notice($user_id, 'pending');
        $email->send_account_pending_to_approvers($user_id);
        return 'pending';
    }

    /**
     * Approve or reject an account.
     *
     * @param string $decision approve | reject
     * @return true|WP_Error
     */
    public static function decide($user_id, $decision, $reason = '')
    {
        $user = get_userdata((int) $user_id);
        if (!$user) {
            return new WP_Error('invalid_user', __('Usuário não encontrado.', 'sciflow-wp'));
        }
        if (!in_array($decision, array('approve', 'reject'), true)) {
            return new WP_Error('invalid_decision', __('Decisão inválida.', 'sciflow-wp'));
        }
        // Privileged accounts are never changed here.
        if (user_can($user, 'manage_options') || user_can($user, 'manage_sciflow')) {
            return new WP_Error('protected', __('Esta conta não passa por aprovação.', 'sciflow-wp'));
        }
        $new = 'approve' === $decision ? 'approved' : 'rejected';
        $old = self::status($user->ID);
        update_user_meta($user->ID, self::META, $new);
        update_user_meta($user->ID, 'sciflow_account_decided_at', current_time('mysql'));
        update_user_meta($user->ID, 'sciflow_account_decided_by', get_current_user_id());
        update_user_meta($user->ID, 'sciflow_account_reason', sanitize_textarea_field($reason));

        if ($old !== $new) {
            (new SciFlow_Email())->send_account_notice($user->ID, $new, $reason);
        }

        /**
         * Fires after an account is approved or rejected.
         *
         * @param int    $user_id
         * @param string $new approved | rejected
         * @param string $old
         */
        do_action('sciflow_account_decided', $user->ID, $new, $old);
        return true;
    }

    /**
     * Approve pending accounts whose e-mail is now in the member list.
     *
     * @return int Number of accounts approved.
     */
    public static function sync_member_list()
    {
        $n = 0;
        foreach (self::users('pending') as $user) {
            if (self::is_member($user->user_email, $user->ID)) {
                self::decide($user->ID, 'approve');
                update_user_meta($user->ID, 'sciflow_account_decided_by', 'list');
                $n++;
            }
        }
        return $n;
    }

    // ─── Handlers ───

    private static function can_decide()
    {
        return current_user_can('manage_sciflow') || current_user_can('manage_options');
    }

    /**
     * AJAX (editor panel).
     */
    public function handle_decision()
    {
        if (!check_ajax_referer('sciflow_nonce', 'nonce', false)) {
            wp_send_json_error(array('message' => __('Sessão expirada. Recarregue a página.', 'sciflow-wp')));
        }
        if (!self::can_decide()) {
            wp_send_json_error(array('message' => __('Permissão insuficiente.', 'sciflow-wp')));
        }
        $result = self::decide(
            absint($_POST['user_id'] ?? 0),
            sanitize_key(wp_unslash($_POST['decision'] ?? '')),
            sanitize_textarea_field(wp_unslash($_POST['reason'] ?? ''))
        );
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        wp_send_json_success(array(
            'message' => 'approve' === ($_POST['decision'] ?? '')
                ? __('Cadastro aprovado. A pessoa foi avisada por e-mail.', 'sciflow-wp')
                : __('Cadastro recusado. A pessoa foi avisada por e-mail.', 'sciflow-wp'),
        ));
    }

    /**
     * admin-post (SciFlow → Cadastros).
     */
    public function handle_admin_decision()
    {
        if (!self::can_decide()) {
            wp_die(esc_html__('Permissão insuficiente.', 'sciflow-wp'), 403);
        }
        check_admin_referer('sciflow_account_decision');
        $result = self::decide(
            absint($_REQUEST['user_id'] ?? 0),
            sanitize_key(wp_unslash($_REQUEST['decision'] ?? '')),
            sanitize_textarea_field(wp_unslash($_REQUEST['reason'] ?? ''))
        );
        $arg = is_wp_error($result) ? array('sf_error' => rawurlencode($result->get_error_message())) : array('sf_done' => sanitize_key($_REQUEST['decision'] ?? ''));
        wp_safe_redirect(add_query_arg($arg, admin_url('admin.php?page=sciflow-accounts')));
        exit;
    }

    /**
     * Save the member list and approve the pending accounts it covers.
     */
    public function handle_save_member_list()
    {
        if (!self::can_decide()) {
            wp_die(esc_html__('Permissão insuficiente.', 'sciflow-wp'), 403);
        }
        check_admin_referer('sciflow_save_member_list');
        $raw = (string) wp_unslash($_POST['approved_emails'] ?? '');
        preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $raw, $m);
        $emails = array_values(array_unique(array_map('strtolower', $m[0])));
        SciFlow_Settings::update(array('approved_emails' => implode("\n", $emails)));
        $approved = self::sync_member_list();
        wp_safe_redirect(add_query_arg(array('sf_list' => count($emails), 'sf_synced' => $approved), admin_url('admin.php?page=sciflow-accounts')));
        exit;
    }

    // ─── wp-admin ───

    public function admin_menu()
    {
        if (!self::enabled()) {
            return;
        }
        $pending = self::pending_count();
        $title = __('Cadastros', 'sciflow-wp') . ($pending ? ' <span class="awaiting-mod">' . (int) $pending . '</span>' : '');
        add_submenu_page('sciflow-settings', __('Cadastros', 'sciflow-wp'), $title, 'manage_sciflow', 'sciflow-accounts', array($this, 'render_admin_page'));
    }

    public function render_admin_page()
    {
        if (!self::can_decide()) {
            wp_die(esc_html__('Permissão insuficiente.', 'sciflow-wp'));
        }
        $labels = self::labels();
        $tab = isset($_GET['status']) && in_array($_GET['status'], array('pending', 'approved', 'rejected'), true) ? sanitize_key($_GET['status']) : 'pending';
        $users = self::users($tab, 300);
        $members = self::member_emails();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Cadastros', 'sciflow-wp'); ?></h1>
            <p class="description"><?php esc_html_e('Só cadastros aprovados podem submeter resumos. Quem está na lista de associados é aprovado automaticamente; os demais aguardam aprovação aqui ou no Painel da editora.', 'sciflow-wp'); ?></p>
            <?php
            if (isset($_GET['sf_done'])) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html('approve' === $_GET['sf_done'] ? __('Cadastro aprovado. A pessoa foi avisada por e-mail.', 'sciflow-wp') : __('Cadastro recusado. A pessoa foi avisada por e-mail.', 'sciflow-wp')) . '</p></div>';
            }
            if (isset($_GET['sf_error'])) {
                echo '<div class="notice notice-error"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['sf_error']))) . '</p></div>';
            }
            if (isset($_GET['sf_list'])) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(
                    /* translators: 1: e-mails in the list, 2: accounts approved now */
                    __('Lista salva com %1$d e-mails. %2$d cadastro(s) pendente(s) aprovado(s) agora.', 'sciflow-wp'),
                    absint($_GET['sf_list']),
                    absint($_GET['sf_synced'] ?? 0)
                )) . '</p></div>';
            }
            ?>
            <ul class="subsubsub">
                <?php $i = 0; foreach ($labels as $key => $label) : ?>
                    <li><a href="<?php echo esc_url(admin_url('admin.php?page=sciflow-accounts&status=' . $key)); ?>" class="<?php echo $tab === $key ? 'current' : ''; ?>"><?php echo esc_html($label); ?> <span class="count">(<?php echo esc_html(count(get_users(array('meta_key' => self::META, 'meta_value' => $key, 'fields' => 'ID')))); ?>)</span></a><?php echo ++$i < count($labels) ? ' |' : ''; ?></li>
                <?php endforeach; ?>
            </ul>
            <table class="wp-list-table widefat fixed striped" style="clear:both;margin-top:8px">
                <thead><tr>
                    <th><?php esc_html_e('Nome', 'sciflow-wp'); ?></th>
                    <th><?php esc_html_e('E-mail', 'sciflow-wp'); ?></th>
                    <th><?php esc_html_e('Instituição', 'sciflow-wp'); ?></th>
                    <th><?php esc_html_e('País', 'sciflow-wp'); ?></th>
                    <th><?php esc_html_e('Cadastro em', 'sciflow-wp'); ?></th>
                    <th><?php esc_html_e('Ações', 'sciflow-wp'); ?></th>
                </tr></thead>
                <tbody>
                <?php if (!$users) : ?>
                    <tr><td colspan="6"><?php esc_html_e('Nenhum cadastro nesta situação.', 'sciflow-wp'); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($users as $user) :
                    $base = wp_nonce_url(admin_url('admin-post.php?action=sciflow_account_decision&user_id=' . $user->ID), 'sciflow_account_decision');
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html($user->display_name); ?></strong></td>
                        <td><?php echo esc_html($user->user_email); ?></td>
                        <td><?php echo esc_html(get_user_meta($user->ID, 'sciflow_institution', true)); ?></td>
                        <td><?php echo esc_html(get_user_meta($user->ID, 'sciflow_country', true)); ?></td>
                        <td><?php echo esc_html(mysql2date(get_option('date_format') . ' H:i', $user->user_registered)); ?></td>
                        <td>
                            <?php if ('approved' !== $tab) : ?>
                                <a class="button button-primary button-small" href="<?php echo esc_url(add_query_arg('decision', 'approve', $base)); ?>"><?php esc_html_e('Aprovar', 'sciflow-wp'); ?></a>
                            <?php endif; ?>
                            <?php if ('rejected' !== $tab) : ?>
                                <a class="button button-small" href="<?php echo esc_url(add_query_arg('decision', 'reject', $base)); ?>" onclick="return confirm('<?php echo esc_js(__('Recusar este cadastro? A pessoa será avisada por e-mail.', 'sciflow-wp')); ?>');"><?php esc_html_e('Recusar', 'sciflow-wp'); ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2 style="margin-top:32px"><?php esc_html_e('Lista de associados (aprovação automática)', 'sciflow-wp'); ?></h2>
            <p class="description"><?php esc_html_e('Cole os e-mails dos associados ativos, por exemplo a coluna de e-mails da planilha. Qualquer formato serve: o sistema encontra os endereços no texto. Ao salvar, os cadastros pendentes com esses e-mails são aprovados.', 'sciflow-wp'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sciflow_save_member_list">
                <?php wp_nonce_field('sciflow_save_member_list'); ?>
                <textarea name="approved_emails" rows="10" class="large-text code" placeholder="nome@instituicao.org"><?php echo esc_textarea(implode("\n", $members)); ?></textarea>
                <p><?php echo esc_html(sprintf(
                    /* translators: %d: e-mails */
                    __('%d e-mails na lista.', 'sciflow-wp'),
                    count($members)
                )); ?></p>
                <?php submit_button(__('Salvar lista e aprovar pendentes', 'sciflow-wp')); ?>
            </form>
        </div>
        <?php
    }

    public function users_column($columns)
    {
        if (self::enabled()) {
            $columns['sciflow_account'] = __('Cadastro SciFlow', 'sciflow-wp');
        }
        return $columns;
    }

    public function users_column_value($value, $column, $user_id)
    {
        if ('sciflow_account' !== $column) {
            return $value;
        }
        $labels = self::labels();
        return esc_html($labels[self::status($user_id)]);
    }
}
