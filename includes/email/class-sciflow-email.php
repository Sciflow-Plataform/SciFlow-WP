<?php
/**
 * Email notification system.
 */

if (!defined('ABSPATH')) {
    exit;
}

class SciFlow_Email
{

    /**
     * Get editor emails for a given event by querying users with the matching role(s).
     *
     * Roles checked:
     *   - enfrute → sciflow_enfrute_editor + sciflow_editor
     *   - semco   → sciflow_semco_editor  + sciflow_editor
     */
    private function get_editor_email($event)
    {
        // Map each event to the relevant editor roles.
        $role_map = array(
            'enfrute' => array('sciflow_enfrute_editor', 'sciflow_editor'),
            'semco' => array('sciflow_semco_editor', 'sciflow_editor'),
        );

        $roles = isset($role_map[$event]) ? $role_map[$event] : array('sciflow_editor');

        $emails = array();
        foreach ($roles as $role) {
            $users = get_users(array(
                'role' => $role,
                'fields' => array('user_email'),
            ));
            foreach ($users as $user) {
                if (!empty($user->user_email) && !in_array($user->user_email, $emails, true)) {
                    $emails[] = $user->user_email;
                }
            }
        }

        // Always include admins.
        $admins = get_users(array(
            'role' => 'administrator',
            'fields' => array('user_email'),
        ));
        foreach ($admins as $admin) {
            if (!empty($admin->user_email) && !in_array($admin->user_email, $emails, true)) {
                $emails[] = $admin->user_email;
            }
        }

        // Additional recipients configured in SciFlow → Configurações.
        $configured = (string) SciFlow_Settings::get($event . '_editor_email', '');
        foreach (array_filter(array_map('trim', explode(',', $configured))) as $email) {
            if (is_email($email) && !in_array($email, $emails, true)) {
                $emails[] = $email;
            }
        }

        // Final fallback: use admin_email if still empty.
        if (empty($emails)) {
            $emails[] = get_option('admin_email');
        }

        return array_filter($emails);
    }

    /**
     * Get event label.
     */
    private function get_event_label($event)
    {
        return SciFlow_Events::full_label($event);
    }

    /**
     * Sender address (settings → admin e-mail).
     */
    public static function get_from_address()
    {
        $from = (string) SciFlow_Settings::get('email_from_address', '');
        return is_email($from) ? $from : (string) get_option('admin_email');
    }

    /**
     * Sender name (settings → organizer → site name).
     */
    public static function get_from_name()
    {
        $name = trim((string) SciFlow_Settings::get('email_from_name', ''));
        if ('' === $name) {
            $name = trim((string) SciFlow_Settings::get('organizer_name', ''));
        }
        if ('' === $name) {
            $name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        }
        // Header injection guard.
        return str_replace(array("\r", "\n", '<', '>', '"'), '', $name);
    }

    /**
     * Standard headers for HTML e-mails.
     */
    public static function get_headers()
    {
        return array(
            'Content-Type: text/html; charset=UTF-8',
            sprintf('From: %s <%s>', self::get_from_name(), self::get_from_address()),
        );
    }

    /**
     * Get the dashboard URL.
     */
    private function get_dashboard_url($post_id = 0)
    {
        $base_url = home_url('/');
        $settings = get_option('sciflow_settings', array());

        if (SciFlow_Pages::exists('author_dashboard')) {
            $base_url = SciFlow_Pages::url('author_dashboard');
        } elseif (!empty($settings['dashboard_url'])) {
            $base_url = $settings['dashboard_url'];
        } elseif (function_exists('wc_get_page_id')) {
            // Fallback to WooCommerce my account page if it exists
            $my_account = wc_get_page_id('myaccount');
            if ($my_account && $my_account > 0) {
                $base_url = get_permalink($my_account);
            }
        }

        // Include the article_id parameter if a post_id is provided
        if ($post_id > 0) {
            if (SciFlow_Pages::exists('article_detail')) {
                $base_url = SciFlow_Pages::url('article_detail');
            }
            return add_query_arg('article_id', $post_id, $base_url);
        }

        return $base_url;
    }

    /**
     * Run $callback once per recipient language, with the locale switched so
     * subject, body and labels are composed in the recipient's language.
     * Without the multilingual interface it runs once for all recipients.
     *
     * @param string|string[] $recipients
     * @param callable        $callback  function (string[] $to)
     */
    private function each_locale($recipients, callable $callback)
    {
        foreach (SciFlow_I18n::group_by_locale($recipients) as $locale => $group) {
            $switched = $locale ? SciFlow_I18n::switch_to($locale) : false;
            try {
                $callback($group);
            } finally {
                SciFlow_I18n::restore($switched);
            }
        }
    }

    /**
     * Get emails of the submitter and correspondent author.
     */
    private function get_author_recipients($post_id)
    {
        $recipients = array();

        // Profile option: all communication goes to the person who submitted.
        if ('1' === (string) SciFlow_Settings::get('notify_submitter_only', '0')) {
            $submitter = get_userdata((int) get_post_meta($post_id, '_sciflow_author_id', true));
            return ($submitter && is_email($submitter->user_email)) ? array($submitter->user_email) : array();
        }

        // 1. Submitter (Inscrito/Usuário Logado no momento da submissão)
        $author_id = get_post_meta($post_id, '_sciflow_author_id', true);
        if ($author_id) {
            $author = get_userdata($author_id);
            if ($author && is_email($author->user_email)) {
                $recipients[] = $author->user_email;
            }
        }

        // 2. Autor Principal Email
        $main_email = get_post_meta($post_id, '_sciflow_main_author_email', true);
        if (is_email($main_email)) {
            $recipients[] = $main_email;
        }

        // 3. Autor Apresentador Email
        $presenting_author = get_post_meta($post_id, '_sciflow_presenting_author', true);
        if (is_numeric($presenting_author)) {
            $coauthors = get_post_meta($post_id, '_sciflow_coauthors', true);
            if (isset($coauthors[$presenting_author]['email']) && is_email($coauthors[$presenting_author]['email'])) {
                $recipients[] = $coauthors[$presenting_author]['email'];
            }
        }

        return array_unique($recipients);
    }

    /**
     * Build common template variables.
     */
    private function get_template_vars($post_id)
    {
        $post = get_post($post_id);
        $event = get_post_meta($post_id, '_sciflow_event', true);
        $status = get_post_meta($post_id, '_sciflow_status', true);
        $sm = new SciFlow_Status_Manager();

        return array(
            'titulo' => wp_strip_all_tags($post->post_title),
            'evento' => $this->get_event_label($event),
            'status' => $sm->get_status_label($status),
            'link' => $this->get_dashboard_url($post_id),
            'site_name' => get_bloginfo('name'),
        );
    }

    /**
     * Send an email.
     */
    private function send($to, $subject, $template, $vars)
    {
        $html = $this->render_template($template, $vars);

        $headers = self::get_headers();

        // Capture wp_mail errors for debugging
        $mail_error_data = null;
        $error_handler = function ($wp_error) use (&$mail_error_data) {
            $mail_error_data = $wp_error;
        };
        add_action('wp_mail_failed', $error_handler);

        $result = wp_mail($to, $subject, $html, $headers);

        remove_action('wp_mail_failed', $error_handler);

        if (!$result || $mail_error_data) {
            $to_str = is_array($to) ? implode(', ', $to) : $to;
            $error_msg = $mail_error_data ? $mail_error_data->get_error_message() : 'wp_mail returned false';
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                    "SciFlow Email Failed. Recipients: " . count((array) $to) . " Error: {$error_msg}",
                    array('source' => 'sciflow_email')
                );
            } elseif (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                error_log("SciFlow Email Failed. Recipients: " . count((array) $to) . " Error: {$error_msg}");
            }
        }

        return $result;
    }

    /**
     * Render an email template.
     */
    private function render_template($template_name, $vars)
    {
        $template_path = SCIFLOW_PATH . 'public/templates/email/' . $template_name . '.php';

        if (!file_exists($template_path)) {
            // Fallback to simple text.
            return $this->render_fallback($vars);
        }

        extract($vars, EXTR_SKIP);
        ob_start();
        include $template_path;
        return ob_get_clean();
    }

    /**
     * Fallback plain HTML.
     */
    private function render_fallback($vars)
    {
        $brand = SciFlow_Branding::email();
        $html = '<div style="font-family:' . esc_attr($brand['font']) . ';max-width:600px;margin:0 auto;padding:20px;color:' . esc_attr($brand['text']) . ';">';
        if ($brand['logo_url']) {
            $html .= '<p><img src="' . esc_url($brand['logo_url']) . '" alt="" style="max-height:56px;max-width:220px;"></p>';
        }
        $html .= '<h2 style="color:' . esc_attr($brand['primary']) . ';">' . esc_html($vars['site_name']) . '</h2>';
        $html .= '<p><strong>' . esc_html__('Trabalho:', 'sciflow-wp') . '</strong> ' . esc_html($vars['titulo']) . '</p>';
        $html .= '<p><strong>' . esc_html__('Evento:', 'sciflow-wp') . '</strong> ' . esc_html($vars['evento']) . '</p>';
        $html .= '<p><strong>' . esc_html__('Status:', 'sciflow-wp') . '</strong> ' . esc_html($vars['status']) . '</p>';
        if (!empty($vars['message'])) {
            $html .= '<p>' . wp_kses_post($vars['message']) . '</p>';
        }

        // Custom button (e.g. for presentation-date confirmation emails).
        if (!empty($vars['btn_url']) && !empty($vars['btn_text'])) {
            $html .= '<p><a href="' . esc_url($vars['btn_url']) . '" style="display:inline-block;padding:12px 24px;background-color:' . esc_attr($brand['primary']) . ';color:' . esc_attr($brand['contrast']) . ';text-decoration:none;border-radius:5px;font-weight:bold;">' . esc_html($vars['btn_text']) . '</a></p>';
        } else {
            $html .= '<p><a href="' . esc_url($vars['link']) . '" style="display:inline-block;padding:10px 20px;background-color:' . esc_attr($brand['primary']) . ';color:' . esc_attr($brand['contrast']) . ';text-decoration:none;border-radius:5px;">' . esc_html__('Acessar Área Logada', 'sciflow-wp') . '</a></p>';
        }

        $html .= '</div>';
        return $html;
    }

    // ─── Specific email methods ───

    /**
     * 1. New submission → All Editors.
     */
    public function send_new_submission($post_id, $event)
    {
        $editor_emails = $this->get_editor_email($event);
        if (empty($editor_emails)) {
            return;
        }

        $this->each_locale($editor_emails, function ($to) use ($post_id) {
            $vars = $this->get_template_vars($post_id);
            $vars['message'] = __('Um novo trabalho foi submetido e requer sua atenção.', 'sciflow-wp');
            $subject = sprintf(__('[%s] Novo Trabalho Submetido: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);
            $this->send($to, $subject, 'new-submission', $vars);
        });
    }

    /**
     * Account notice to the person who registered (pending / approved / rejected).
     *
     * @param string $type   pending | approved | rejected
     * @param string $reason Optional note from the approver.
     */
    public function send_account_notice($user_id, $type, $reason = '')
    {
        $user = get_userdata((int) $user_id);
        if (!$user || !is_email($user->user_email)) {
            return;
        }
        $this->each_locale(array($user->user_email), function ($to) use ($user, $type, $reason) {
            $events = SciFlow_Events::enabled();
            $event = $events ? reset($events) : null;
            $evento = $event ? $event['full_label'] : get_bloginfo('name');
            $vars = array(
                'site_name' => get_bloginfo('name'),
                'reason'    => '',
                'details'   => '',
                'link'      => '',
                'btn_text'  => '',
            );
            if ('approved' === $type) {
                $vars['headline'] = __('Cadastro aprovado', 'sciflow-wp');
                /* translators: 1: name, 2: event */
                $vars['message'] = sprintf(__('Olá, %1$s! Seu cadastro foi aprovado e o envio de resumos para o %2$s está liberado.', 'sciflow-wp'), esc_html($user->display_name), esc_html($evento));
                $vars['link'] = SciFlow_Pages::url('submission');
                $vars['btn_text'] = __('Submeter resumo', 'sciflow-wp');
            } elseif ('rejected' === $type) {
                $vars['headline'] = __('Cadastro não aprovado', 'sciflow-wp');
                /* translators: 1: name, 2: event */
                $vars['message'] = sprintf(__('Olá, %1$s. Não foi possível confirmar seu cadastro para submeter resumos ao %2$s. Se você é associado ativo, responda a este e-mail ou fale com a organização.', 'sciflow-wp'), esc_html($user->display_name), esc_html($evento));
                $vars['reason'] = $reason;
            } else {
                $vars['headline'] = __('Cadastro recebido', 'sciflow-wp');
                /* translators: 1: name, 2: event */
                $vars['message'] = sprintf(__('Olá, %1$s! Recebemos seu cadastro no %2$s. A organização vai confirmar sua associação e você receberá um e-mail quando o envio de resumos for liberado.', 'sciflow-wp'), esc_html($user->display_name), esc_html($evento));
                $vars['link'] = SciFlow_Pages::url('author_dashboard');
                $vars['btn_text'] = __('Acessar Meu Painel', 'sciflow-wp');
            }
            $subject = sprintf('[%s] %s', $evento, $vars['headline']);
            $this->send($to, $subject, 'account-notice', $vars);
        });
    }

    /**
     * New account waiting for approval → administrators and editors.
     */
    public function send_account_pending_to_approvers($user_id)
    {
        $user = get_userdata((int) $user_id);
        if (!$user) {
            return;
        }
        $events = SciFlow_Events::enabled();
        $slug = $events ? key($events) : 'enfrute';
        $recipients = $this->get_editor_email($slug);
        if (empty($recipients)) {
            return;
        }
        $this->each_locale($recipients, function ($to) use ($user) {
            $events = SciFlow_Events::enabled();
            $event = $events ? reset($events) : null;
            $evento = $event ? $event['full_label'] : get_bloginfo('name');
            $details = '<strong>' . esc_html($user->display_name) . '</strong><br>' . esc_html($user->user_email)
                . '<br>' . esc_html(trim(get_user_meta($user->ID, 'sciflow_institution', true) . ', ' . get_user_meta($user->ID, 'sciflow_country', true), ', '));
            $vars = array(
                'site_name' => get_bloginfo('name'),
                'headline'  => __('Novo cadastro para aprovar', 'sciflow-wp'),
                'message'   => __('Uma pessoa se cadastrou e aguarda a aprovação para submeter resumos. Confira se ela é associada ativa e aprove ou recuse o cadastro.', 'sciflow-wp'),
                'details'   => $details,
                'reason'    => '',
                'link'      => SciFlow_Pages::exists('editor_dashboard') ? add_query_arg('tab', 'accounts', SciFlow_Pages::url('editor_dashboard')) : admin_url('admin.php?page=sciflow-accounts'),
                'btn_text'  => __('Ver cadastros pendentes', 'sciflow-wp'),
            );
            $subject = sprintf('[%s] %s: %s', $evento, $vars['headline'], $user->display_name);
            $this->send($to, $subject, 'account-notice', $vars);
        });
    }

    /**
     * Get all editor emails across all configured events.
     */
    private function get_all_editor_emails()
    {
        $all_emails = array();
        foreach (array_keys(SciFlow_Events::all()) as $event) {
            $emails = $this->get_editor_email($event);
            $all_emails = array_merge($all_emails, $emails);
        }
        return array_unique($all_emails);
    }

    /**
     * Confirmation email for authors.
     */
    public function send_submission_confirmation($post_id)
    {
        $recipients = $this->get_author_recipients($post_id);
        if (empty($recipients)) {
            return;
        }

        $this->each_locale($recipients, function ($to) use ($post_id) {
            $vars = $this->get_template_vars($post_id);
            $vars['message'] = __('Recebemos sua submissão com sucesso! Você pode acompanhar o status pelo seu painel.', 'sciflow-wp');
            $subject = sprintf(__('[%s] Confirmação de Submissão: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);
            $this->send($to, $subject, 'submission-confirmation', $vars);
        });
    }

    /**
     * 2. Reviewer assigned → Reviewer.
     */
    public function send_assigned_reviewer($post_id, $reviewer_id)
    {
        $reviewer = get_userdata($reviewer_id);
        if (!$reviewer) {
            return;
        }

        $this->each_locale(array($reviewer->user_email), function ($to) use ($post_id) {
            $vars = $this->get_template_vars($post_id);
            $vars['message'] = __('Você foi designado para avaliar o trabalho abaixo.', 'sciflow-wp');
            $subject = sprintf(__('[%s] Trabalho Atribuído Para Revisão: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);
            $this->send($to, $subject, 'assigned-reviewer', $vars);
        });
    }

    /**
     * Notify author that work has been assigned to a reviewer and is under evaluation.
     */
    public function send_evaluation_notification($post_id)
    {
        $recipients = $this->get_author_recipients($post_id);
        if (empty($recipients)) {
            return;
        }

        $this->each_locale($recipients, function ($to) use ($post_id) {
            $vars = $this->get_template_vars($post_id);
            $vars['message'] = __('Seu trabalho foi enviado para avaliação pela Comissão Científica. Você receberá uma notificação assim que o parecer estiver disponível.', 'sciflow-wp');
            $subject = sprintf(__('[%s] Trabalho em Avaliação: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);
            $this->send($to, $subject, 'evaluation-notification', $vars);
        });
    }

    /**
     * 3. Review complete → Editor.
     */
    public function send_review_complete($post_id)
    {
        $event = get_post_meta($post_id, '_sciflow_event', true);
        $editor_email = $this->get_editor_email($event);

        $this->each_locale($editor_email, function ($to) use ($post_id) {
            $vars = $this->get_template_vars($post_id);
            $vars['message'] = __('Um revisor completou a avaliação do trabalho abaixo.', 'sciflow-wp');
            $subject = sprintf(__('[%s] Revisão Concluída: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);
            $this->send($to, $subject, 'review-complete', $vars);
        });
    }

    /**
     * 4. Editorial decision → Author.
     */
    public function send_editorial_decision($post_id, $decision, $notes)
    {
        $recipients = $this->get_author_recipients($post_id);
        if (empty($recipients)) {
            return;
        }

        $this->each_locale($recipients, function ($to) use ($post_id, $decision, $notes) {
            $vars = $this->get_template_vars($post_id);
            $simple = !SciFlow_Profile::poster_workflow();

            $decision_labels = array(
                'approve' => $simple ? __('Aceito', 'sciflow-wp') : __('Aprovado', 'sciflow-wp'),
                'reject' => $simple ? __('Rejeitado', 'sciflow-wp') : __('Reprovado', 'sciflow-wp'),
                'return_to_author' => $simple ? __('Aceito com correções', 'sciflow-wp') : __('Devolvido para Alterações', 'sciflow-wp'),
                'approved_with_considerations' => __('Necessita Alterações', 'sciflow-wp'),
                'return_to_reviewer' => __('Enviado para Reavaliação', 'sciflow-wp'),
                // Poster decisions.
                'approve_poster'     => __('Pôster Aprovado', 'sciflow-wp'),
                'reject_poster'      => __('Pôster Reprovado', 'sciflow-wp'),
                'request_new_poster' => __('Pôster Necessita Correção', 'sciflow-wp'),
            );

            // Only notify author for these specific decisions.
            if (!isset($decision_labels[$decision])) {
                return;
            }
            // Re-evaluation requests are internal when the editor validates reviews.
            if ($simple && 'return_to_reviewer' === $decision) {
                return;
            }

            $vars['decision'] = $decision;
            $vars['decision_label'] = $decision_labels[$decision];
            $vars['notes'] = $notes;
            $vars['message'] = sprintf(
                __('O editor tomou uma decisão sobre seu trabalho: <strong>%s</strong>.', 'sciflow-wp'),
                $vars['decision_label']
            );
            if ($simple && 'return_to_author' === $decision) {
                $vars['message'] .= ' ' . __('Faça as correções indicadas e envie a nova versão pelo seu painel. Há uma única rodada de correções.', 'sciflow-wp');
            }
            if ($simple && 'approve' === $decision) {
                $modality = get_post_meta($post_id, '_sciflow_modality_final', true);
                if ($modality) {
                    $vars['message'] .= ' ' . sprintf(__('Modalidade de apresentação: <strong>%s</strong>.', 'sciflow-wp'), SciFlow_Profile::modality_label($modality));
                }
                if (SciFlow_Profile::flag('manual_enablement')) {
                    $vars['message'] .= ' ' . __('Lembre-se: a aceitação não isenta da taxa de inscrição, e pelo menos um dos autores deve estar inscrito no congresso para apresentar o trabalho.', 'sciflow-wp');
                }
            }

            $subject = sprintf(__('[%s] Decisão Editorial: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);

            $this->send($to, $subject, 'editorial-decision', $vars);
        });
    }

    /**
     * 5. Returned to reviewer → Reviewer.
     */
    public function send_returned_to_reviewer($post_id)
    {
        $reviewer_id = get_post_meta($post_id, '_sciflow_reviewer_id', true);
        $reviewer = get_userdata($reviewer_id);
        if (!$reviewer) {
            return;
        }

        $this->each_locale(array($reviewer->user_email), function ($to) use ($post_id) {
            $vars = $this->get_template_vars($post_id);
            $vars['message'] = __('O editor solicitou que você reavalie o trabalho abaixo após as alterações ou considerações editoriais.', 'sciflow-wp');
            $subject = sprintf(__('[%s] Reavaliação Solicitada: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);
            $this->send($to, $subject, 'assigned-reviewer', $vars);
        });
    }

    /**
     * 6. Approval + poster request → Author.
     */
    public function send_poster_request($post_id)
    {
        $vars = $this->get_template_vars($post_id);
        // Override status with a friendlier label for the author email.
        $vars['status'] = __('Aprovado — Aguardando Pôster', 'sciflow-wp');
        $vars['link'] = $this->get_poster_upload_url(); // Specific URL for poster upload
        $vars['headline'] = __('Trabalho Aprovado', 'sciflow-wp');
        $vars['is_request'] = true;
        $recipients = $this->get_author_recipients($post_id);

        if (empty($recipients)) {
            return;
        }

        $vars['message'] = __('Seu trabalho foi aprovado! Por favor, envie o pôster em formato PDF.', 'sciflow-wp');

        $subject = sprintf(__('[%s] Trabalho Aprovado — Envie Seu Pôster: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);

        $this->send($recipients, $subject, 'poster-request', $vars);
    }

    /**
     * Confirmation email to the author after submitting a poster.
     */
    public function send_poster_submitted($post_id)
    {
        $vars = $this->get_template_vars($post_id);
        $recipients = $this->get_author_recipients($post_id);

        if (empty($recipients)) {
            return;
        }

        $status = get_post_meta($post_id, '_sciflow_status', true);
        $is_resubmit = ($status === 'poster_reenviado');

        $vars['message'] = $is_resubmit
            ? __('Seu pôster corrigido foi recebido. O comitê irá avaliar e você será notificado em breve.', 'sciflow-wp')
            : __('Recebemos seu pôster! Ele está sendo avaliado pelo comitê científico.', 'sciflow-wp');
        $vars['headline'] = $is_resubmit
            ? __('Pôster Corrigido Recebido', 'sciflow-wp')
            : __('Pôster Recebido com Sucesso', 'sciflow-wp');
        $vars['is_request'] = false;

        $subject = $is_resubmit
            ? sprintf(__('[%s] Pôster Corrigido Recebido: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo'])
            : sprintf(__('[%s] Pôster Enviado: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);

        $this->send($recipients, $subject, 'poster-request', $vars);
    }

    /**
     * Get the poster upload URL.
     */
    private function get_poster_upload_url()
    {
        if (SciFlow_Pages::exists('poster_upload')) {
            return SciFlow_Pages::url('poster_upload');
        }

        // Fallback to dashboard
        return $this->get_dashboard_url();
    }

    /**
     * 7. Confirmation needed (ranking selection) → Author.
     */
    public function send_confirmation_needed($post_id)
    {
        $vars = $this->get_template_vars($post_id);
        $recipients = $this->get_author_recipients($post_id);

        if (empty($recipients)) {
            return;
        }

        $deadline = get_post_meta($post_id, '_sciflow_confirmation_deadline', true);
        $vars['deadline'] = $deadline ? wp_date('d/m/Y H:i', strtotime($deadline)) : '---';
        
        $settings = get_option('sciflow_settings', array());
        $custom_text = $settings['ranking_email_text'] ?? '';
        
        if (!empty($custom_text)) {
            $author_name = '';
            $author_id = get_post_meta($post_id, '_sciflow_author_id', true);
            if ($author_id) {
                $author = get_userdata($author_id);
                if ($author) {
                    $author_name = $author->display_name;
                }
            }
            
            $message = str_replace(
                array('[NOME]', '[NOME DO RESUMO]', '[EVENTO]', '[PRAZO]'),
                array($author_name, $vars['titulo'], $vars['evento'], $vars['deadline']),
                $custom_text
            );
            $vars['message'] = nl2br(wp_kses_post($message));
        } else {
            $vars['message'] = sprintf(
                __('Seu trabalho foi selecionado para apresentação! Confirme até <strong>%s</strong> (3 dias).', 'sciflow-wp'),
                $vars['deadline']
            );
        }

        $subject = sprintf(__('[%s] Confirmação de Apresentação: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);

        $this->send($recipients, $subject, 'confirmation-needed', $vars);
    }

    /**
     * 8. Status Changed → Editor.
     * Triggered for various status transitions where the editor needs to be informed,
     * such as when a reviewer returns an evaluation.
     */
    public function send_status_change_to_editor($post_id, $new_status, $old_status)
    {
        // Only notify the editor when they need to take action.
        // - 'aguardando_decisao'    → reviewer submitted a review, editor must decide
        // - 'submetido_com_revisao' → author resubmitted after correction, editor must review again
        // New submissions ('submetido') are already covered by send_new_submission().
        $action_required_statuses = array(
            'aguardando_decisao',
            'submetido_com_revisao',
            'poster_enviado',
            'poster_reenviado',
        );

        if (!in_array($new_status, $action_required_statuses, true)) {
            return;
        }
        // The reviewer's evaluation already triggers send_review_complete().
        if ('aguardando_decisao' === $new_status && !SciFlow_Profile::poster_workflow()) {
            return;
        }

        $event = get_post_meta($post_id, '_sciflow_event', true);
        $editor_email = $this->get_editor_email($event);
        if (empty($editor_email)) {
            return;
        }

        $this->each_locale($editor_email, function ($to) use ($post_id, $new_status, $old_status) {
            $vars = $this->get_template_vars($post_id);

            // Choose a context-specific headline and subject.
            if ($new_status === 'submetido_com_revisao') {
                $vars['message'] = __('O autor submeteu o trabalho com alterações.', 'sciflow-wp');
                $vars['headline'] = __('Trabalho Submetido com Alterações', 'sciflow-wp');
                $subject_key = __('[%s] Trabalho Submetido com Alterações: %s', 'sciflow-wp');
            } elseif ($new_status === 'poster_enviado') {
                $vars['message'] = __('O autor enviou o pôster final para este trabalho.', 'sciflow-wp');
                $vars['headline'] = __('Pôster Enviado pelo Autor', 'sciflow-wp');
                $subject_key = __('[%s] Alteração de Status: %s', 'sciflow-wp');
            } elseif ($new_status === 'poster_reenviado') {
                $vars['message'] = __('O autor reenviou o pôster após as correções solicitadas.', 'sciflow-wp');
                $vars['headline'] = __('Pôster Corrigido Enviado', 'sciflow-wp');
                $subject_key = __('[%s] Alteração de Status: %s', 'sciflow-wp');
            } else {
                $vars['headline'] = __('Alteração de Status', 'sciflow-wp');
                $subject_key = __('[%s] Alteração de Status: %s', 'sciflow-wp');
            }

            $sm = new SciFlow_Status_Manager();
            $vars['old_status_label'] = $sm->get_status_label($old_status);

            $subject = sprintf($subject_key, $vars['evento'], $vars['titulo']);

            $this->send($to, $subject, 'editor-status-change', $vars);
        });
    }

    /**
     * Send email to authors of forgotten articles (status: Necessita Alterações).
     */
    public function send_forgotten_article_notification($post_id, $custom_text)
    {
        $vars = $this->get_template_vars($post_id);
        $recipients = $this->get_author_recipients($post_id);

        if (empty($recipients)) {
            return;
        }

        $author_name = '';
        $author_id = get_post_meta($post_id, '_sciflow_author_id', true);
        if ($author_id) {
            $author = get_userdata($author_id);
            if ($author) {
                $author_name = $author->display_name;
            }
        }

        // Replace tags
        $message = str_replace(
            array('[NOME]', '[NOME DO RESUMO]', '[EVENTO]'),
            array($author_name, $vars['titulo'], $vars['evento']),
            $custom_text
        );

        $vars['message'] = nl2br(esc_html($message));
        $subject = sprintf(__('[%s] Lembrete: Alterações Necessárias em seu Trabalho', 'sciflow-wp'), $vars['evento']);

        $this->send($recipients, $subject, 'fallback', $vars);
    }

    /**
     * Send email to authors of forgotten posters (status: Pôster Necessita Correção).
     */
    public function send_forgotten_poster_notification($post_id, $custom_text)
    {
        $vars = $this->get_template_vars($post_id);
        $recipients = $this->get_author_recipients($post_id);

        if (empty($recipients)) {
            return;
        }

        $author_name = '';
        $author_id = get_post_meta($post_id, '_sciflow_author_id', true);
        if ($author_id) {
            $author = get_userdata($author_id);
            if ($author) {
                $author_name = $author->display_name;
            }
        }

        // Replace tags
        $message = str_replace(
            array('[NOME]', '[NOME DO RESUMO]', '[EVENTO]'),
            array($author_name, $vars['titulo'], $vars['evento']),
            $custom_text
        );

        $vars['message'] = nl2br(esc_html($message));
        $subject = sprintf(__('[%s] Lembrete: Reenvio de Pôster Necessário', 'sciflow-wp'), $vars['evento']);

        $this->send($recipients, $subject, 'fallback', $vars);
    }
    /**
     * Send email to authors of unsubmitted posters (status: Aprovado / Aguardando Pôster).
     */
    public function send_unsubmitted_poster_notification($post_id, $custom_text)
    {
        $vars = $this->get_template_vars($post_id);
        $recipients = $this->get_author_recipients($post_id);

        if (empty($recipients)) {
            return;
        }

        $author_name = '';
        $author_id = get_post_meta($post_id, '_sciflow_author_id', true);
        if ($author_id) {
            $author = get_userdata($author_id);
            if ($author) {
                $author_name = $author->display_name;
            }
        }

        // Replace tags
        $message = str_replace(
            array('[NOME]', '[NOME DO RESUMO]', '[EVENTO]'),
            array($author_name, $vars['titulo'], $vars['evento']),
            $custom_text
        );

        $vars['message'] = nl2br(esc_html($message));
        $subject = sprintf(__('[%s] Lembrete: Envio de Pôster Necessário', 'sciflow-wp'), $vars['evento']);

        $this->send($recipients, $subject, 'fallback', $vars);
    }

    /**
     * Send personalised presentation-date email with tokenised confirmation link.
     *
     * @param int    $post_id      Article ID.
     * @param string $custom_text  Body text with [NOME], [NOME DO RESUMO], [EVENTO], [DATA_APRESENTACAO] tags.
     * @param string $btn_text     Button label.
     * @param string $confirm_url  Tokenised confirmation URL.
     */
    public function send_presentation_date_email($post_id, $custom_text, $btn_text, $confirm_url)
    {
        $vars       = $this->get_template_vars($post_id);
        $recipients = $this->get_author_recipients($post_id);

        if (empty($recipients)) {
            return;
        }

        $author_name = '';
        $author_id   = get_post_meta($post_id, '_sciflow_author_id', true);
        if ($author_id) {
            $author = get_userdata($author_id);
            if ($author) {
                $author_name = $author->display_name;
            }
        }

        $pdate = get_post_meta($post_id, '_sciflow_presentation_date', true);

        $message = str_replace(
            array('[NOME]', '[NOME DO RESUMO]', '[EVENTO]', '[DATA_APRESENTACAO]'),
            array($author_name, $vars['titulo'], $vars['evento'], $pdate),
            $custom_text
        );

        $vars['message']  = nl2br(wp_kses_post($message));
        $vars['btn_text'] = $btn_text;
        $vars['btn_url']  = $confirm_url;

        $subject = sprintf(__('[%s] Data de Apresentação: %s', 'sciflow-wp'), $vars['evento'], $vars['titulo']);

        // Use extended fallback that includes a custom button when btn_url is set.
        $this->send($recipients, $subject, 'fallback', $vars);
    }
}
