<?php
/**
 * Editorial actions used by the front-end panels (1.3.0).
 *
 *  - final presentation modality of accepted works;
 *  - authors registered in the congress ("habilitados"): at least one author
 *    of an accepted work must be registered to present it;
 *  - reviewer languages and reviewer accounts;
 *  - CSV exports (all abstracts / final programme).
 */

if (!defined('ABSPATH')) {
    exit;
}

class SciFlow_Editor_Actions
{
    public function __construct()
    {
        add_action('wp_ajax_sciflow_set_modality', array($this, 'handle_set_modality'));
        add_action('wp_ajax_sciflow_set_registered_authors', array($this, 'handle_set_registered_authors'));
        add_action('wp_ajax_sciflow_save_review_languages', array($this, 'handle_save_review_languages'));
        add_action('wp_ajax_sciflow_add_reviewer', array($this, 'handle_add_reviewer'));
        add_action('admin_post_sciflow_export_abstracts', array($this, 'handle_export'));
    }

    private function verify()
    {
        if (!check_ajax_referer('sciflow_nonce', 'nonce', false)) {
            wp_send_json_error(array('message' => __('Sessão expirada. Recarregue a página.', 'sciflow-wp')));
        }
        if (!is_user_logged_in()) {
            wp_send_json_error(array('message' => __('Você precisa estar logado.', 'sciflow-wp')));
        }
    }

    /**
     * Final modality of a work.
     */
    public function handle_set_modality()
    {
        $this->verify();
        $post_id = absint($_POST['post_id'] ?? 0);
        if (!SciFlow_Security::can_manage_submission($post_id)) {
            wp_send_json_error(array('message' => __('Permissão insuficiente.', 'sciflow-wp')));
        }
        $modality = sanitize_key(wp_unslash($_POST['modality'] ?? ''));
        if ('' !== $modality && !in_array($modality, SciFlow_Profile::MODALITIES, true)) {
            wp_send_json_error(array('message' => __('Modalidade inválida.', 'sciflow-wp')));
        }
        update_post_meta($post_id, '_sciflow_modality_final', $modality);
        wp_send_json_success(array(
            'message' => __('Modalidade atualizada.', 'sciflow-wp'),
            'label'   => SciFlow_Profile::modality_label($modality),
        ));
    }

    /**
     * Store which authors are registered in the congress.
     */
    public static function set_registered_authors($post_id, array $indexes)
    {
        $total = count(SciFlow_Profile::get_authors($post_id));
        $clean = array();
        foreach ($indexes as $i) {
            $i = (int) $i;
            if ($i >= 0 && $i < $total) {
                $clean[] = $i;
            }
        }
        $clean = array_values(array_unique($clean));
        sort($clean);
        update_post_meta($post_id, '_sciflow_registered_authors', $clean);
        update_post_meta($post_id, '_sciflow_enabled', $clean ? '1' : '0');
        update_post_meta($post_id, '_sciflow_enabled_by', get_current_user_id());
        update_post_meta($post_id, '_sciflow_enabled_at', current_time('mysql'));

        /**
         * Fires after the registered authors of a work change.
         *
         * @param int   $post_id
         * @param int[] $clean
         */
        do_action('sciflow_registered_authors_changed', $post_id, $clean);
        return $clean;
    }

    public function handle_set_registered_authors()
    {
        $this->verify();
        $post_id = absint($_POST['post_id'] ?? 0);
        if (!SciFlow_Security::can_manage_submission($post_id)) {
            wp_send_json_error(array('message' => __('Permissão insuficiente.', 'sciflow-wp')));
        }
        $status = get_post_meta($post_id, '_sciflow_status', true);
        if (!in_array($status, SciFlow_Profile::accepted_statuses(), true)) {
            wp_send_json_error(array('message' => __('A habilitação só é possível para trabalhos aceitos.', 'sciflow-wp')));
        }
        $indexes = isset($_POST['authors']) ? array_map('absint', (array) $_POST['authors']) : array();
        $clean = self::set_registered_authors($post_id, $indexes);
        wp_send_json_success(array(
            'message' => $clean
                ? __('Habilitação salva: o trabalho pode entrar no programa final.', 'sciflow-wp')
                : __('Nenhum autor inscrito: o trabalho fica fora do programa final.', 'sciflow-wp'),
            'enabled' => !empty($clean),
        ));
    }

    /**
     * Languages the current reviewer can review.
     */
    public function handle_save_review_languages()
    {
        $this->verify();
        if (!current_user_can('sciflow_review') && !current_user_can('manage_sciflow')) {
            wp_send_json_error(array('message' => __('Permissão insuficiente.', 'sciflow-wp')));
        }
        $target = get_current_user_id();
        // Editors may edit any reviewer's languages.
        if (!empty($_POST['user_id']) && current_user_can('assign_sciflow_reviewers')) {
            $target = absint($_POST['user_id']);
        }
        $langs = array_values(array_intersect(SciFlow_Profile::LANGUAGES, array_map('sanitize_key', (array) ($_POST['languages'] ?? array()))));
        if (!$langs) {
            wp_send_json_error(array('message' => __('Selecione ao menos um idioma.', 'sciflow-wp')));
        }
        update_user_meta($target, 'sciflow_review_languages', $langs);
        wp_send_json_success(array('message' => __('Idiomas de revisão salvos.', 'sciflow-wp')));
    }

    /**
     * Create (or promote) a reviewer account.
     */
    public function handle_add_reviewer()
    {
        $this->verify();
        if (!current_user_can('assign_sciflow_reviewers') || !current_user_can('manage_sciflow')) {
            wp_send_json_error(array('message' => __('Permissão insuficiente.', 'sciflow-wp')));
        }
        $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $langs = array_values(array_intersect(SciFlow_Profile::LANGUAGES, array_map('sanitize_key', (array) ($_POST['languages'] ?? array()))));
        if ('' === $name || !is_email($email)) {
            wp_send_json_error(array('message' => __('Informe nome e e-mail válidos.', 'sciflow-wp')));
        }
        if (!$langs) {
            wp_send_json_error(array('message' => __('Selecione ao menos um idioma.', 'sciflow-wp')));
        }

        $user = get_user_by('email', $email);
        $created = false;
        if ($user) {
            $user->add_role('sciflow_revisor');
        } else {
            $login = sanitize_user(current(explode('@', $email)), true);
            $base = $login ? $login : 'revisor';
            $login = $base;
            $n = 1;
            while (username_exists($login)) {
                $login = $base . '-' . (++$n);
            }
            $user_id = wp_insert_user(array(
                'user_login'   => $login,
                'user_email'   => $email,
                'user_pass'    => wp_generate_password(20),
                'display_name' => $name,
                'nickname'     => $name,
                'role'         => 'sciflow_revisor',
            ));
            if (is_wp_error($user_id)) {
                wp_send_json_error(array('message' => $user_id->get_error_message()));
            }
            $user = get_userdata($user_id);
            $created = true;
        }

        update_user_meta($user->ID, 'sciflow_review_languages', $langs);
        $locale = SciFlow_I18n::normalize(sanitize_text_field(wp_unslash($_POST['locale'] ?? '')));
        if ($locale) {
            update_user_meta($user->ID, 'locale', $locale);
            update_user_meta($user->ID, SciFlow_I18n::META, $locale);
        }

        if ($created) {
            // Standard WordPress e-mail with the link to set the password.
            $switched = SciFlow_I18n::switch_to(SciFlow_I18n::user_locale($user->ID));
            wp_new_user_notification($user->ID, null, 'user');
            SciFlow_I18n::restore($switched);
        }

        wp_send_json_success(array(
            'message' => $created
                ? __('Revisor cadastrado. Ele receberá um e-mail para definir a senha.', 'sciflow-wp')
                : __('Usuário existente promovido a revisor.', 'sciflow-wp'),
        ));
    }

    /**
     * Reviewers with languages and workload.
     *
     * @return array<int, array{user:WP_User, languages:string[], assigned:int, pending:int}>
     */
    public static function reviewers()
    {
        $users = get_users(array(
            'role__in' => array('sciflow_revisor', 'sciflow_editor', 'sciflow_enfrute_revisor', 'sciflow_semco_revisor'),
            'orderby'  => 'display_name',
        ));
        $out = array();
        foreach ($users as $user) {
            $assigned = get_posts(array(
                'post_type'      => SciFlow_Events::post_types(),
                'post_status'    => 'any',
                'posts_per_page' => -1,
                'fields'         => 'ids',
                'meta_key'       => '_sciflow_reviewer_id',
                'meta_value'     => $user->ID,
            ));
            $pending = 0;
            foreach ($assigned as $pid) {
                if ('em_avaliacao' === get_post_meta($pid, '_sciflow_status', true)) {
                    $pending++;
                }
            }
            $out[] = array(
                'user'      => $user,
                'languages' => SciFlow_Profile::reviewer_languages($user->ID),
                'assigned'  => count($assigned),
                'pending'   => $pending,
                'is_editor' => in_array('sciflow_editor', (array) $user->roles, true),
            );
        }
        return $out;
    }

    /**
     * CSV export: all abstracts or the final programme (accepted + registered).
     */
    public function handle_export()
    {
        if (!current_user_can('manage_sciflow')) {
            wp_die(esc_html__('Permissão insuficiente.', 'sciflow-wp'), 403);
        }
        check_admin_referer('sciflow_export_abstracts');
        $type = (isset($_GET['type']) && 'program' === $_GET['type']) ? 'program' : 'all';

        $sm = new SciFlow_Status_Manager();
        $posts = get_posts(array(
            'post_type'      => SciFlow_Events::post_types(),
            'post_status'    => array('publish', 'draft', 'pending', 'private'),
            'posts_per_page' => -1,
            'orderby'        => 'date',
            'order'          => 'ASC',
        ));
        $max_authors = max(1, SciFlow_Profile::int('max_authors', 8));
        $labels = SciFlow_Profile::section_labels();

        $header = array(
            __('ID', 'sciflow-wp'), __('Status', 'sciflow-wp'), __('Título', 'sciflow-wp'), __('Idioma', 'sciflow-wp'),
            __('Área temática', 'sciflow-wp'), __('Modalidade preferida', 'sciflow-wp'), __('Modalidade final', 'sciflow-wp'),
            __('Habilitado (autor inscrito)', 'sciflow-wp'), __('Autores inscritos', 'sciflow-wp'), __('Apresentador', 'sciflow-wp'),
            __('Submetido por', 'sciflow-wp'), __('E-mail de quem submeteu', 'sciflow-wp'), __('Revisor', 'sciflow-wp'),
            __('Recomendação do revisor', 'sciflow-wp'), __('Palavras-chave', 'sciflow-wp'),
        );
        for ($i = 1; $i <= $max_authors; $i++) {
            /* translators: %d: author position */
            $header[] = sprintf(__('Autor %d', 'sciflow-wp'), $i);
            /* translators: %d: author position */
            $header[] = sprintf(__('Afiliação %d', 'sciflow-wp'), $i);
            /* translators: %d: author position */
            $header[] = sprintf(__('País %d', 'sciflow-wp'), $i);
            /* translators: %d: author position */
            $header[] = sprintf(__('E-mail %d', 'sciflow-wp'), $i);
        }
        foreach (SciFlow_Profile::SECTIONS as $key) {
            $header[] = $labels[$key];
        }
        $header[] = __('Caracteres', 'sciflow-wp');

        $recommendations = array(
            'approved'                     => __('Aceito', 'sciflow-wp'),
            'approved_with_considerations' => __('Aceito com correções', 'sciflow-wp'),
            'rejected'                     => __('Rejeitado', 'sciflow-wp'),
        );

        $rows = array();
        foreach ($posts as $post) {
            $status = $sm->get_status($post->ID);
            if ('rascunho' === $status) {
                continue;
            }
            $accepted = in_array($status, SciFlow_Profile::accepted_statuses(), true);
            if ('program' === $type && (!$accepted || !SciFlow_Profile::is_enabled($post->ID))) {
                continue;
            }
            $authors = SciFlow_Profile::get_authors($post->ID);
            $registered = SciFlow_Profile::registered_authors($post->ID);
            $presenting = SciFlow_Profile::presenting_index($post->ID);
            $submitter = get_userdata((int) get_post_meta($post->ID, '_sciflow_author_id', true));
            $reviewer = get_userdata((int) get_post_meta($post->ID, '_sciflow_reviewer_id', true));
            $rec = get_post_meta($post->ID, '_sciflow_reviewer_decision', true);
            $langs = SciFlow_Profile::languages();
            $lang = get_post_meta($post->ID, '_sciflow_language', true);
            $sections = SciFlow_Profile::get_sections($post->ID);

            $reg_names = array();
            foreach ($registered as $idx) {
                if (isset($authors[$idx])) {
                    $reg_names[] = $authors[$idx]['name'];
                }
            }

            $row = array(
                SciFlow_Status_Manager::get_visual_id($post->ID),
                $sm->get_status_label($status),
                wp_strip_all_tags($post->post_title),
                isset($langs[$lang]) ? $langs[$lang] : $lang,
                SciFlow_Profile::area_label(get_post_meta($post->ID, '_sciflow_knowledge_area', true)),
                SciFlow_Profile::modality_label(get_post_meta($post->ID, '_sciflow_modality_pref', true)),
                SciFlow_Profile::modality_label(get_post_meta($post->ID, '_sciflow_modality_final', true)),
                $accepted ? (SciFlow_Profile::is_enabled($post->ID) ? __('Sim', 'sciflow-wp') : __('Não', 'sciflow-wp')) : '',
                implode('; ', $reg_names),
                isset($authors[$presenting]) ? $authors[$presenting]['name'] : '',
                $submitter ? $submitter->display_name : '',
                $submitter ? $submitter->user_email : '',
                $reviewer ? $reviewer->display_name : '',
                isset($recommendations[$rec]) ? $recommendations[$rec] : '',
                implode('; ', (array) get_post_meta($post->ID, '_sciflow_keywords', true)),
            );
            for ($i = 0; $i < $max_authors; $i++) {
                $a = isset($authors[$i]) ? $authors[$i] : array('name' => '', 'institution' => '', 'country' => '', 'email' => '');
                $row[] = $a['name'];
                $row[] = $a['institution'];
                $row[] = $a['country'] ?? '';
                $row[] = $a['email'];
            }
            $total = 0;
            foreach (SciFlow_Profile::SECTIONS as $key) {
                $row[] = html_entity_decode(wp_strip_all_tags($sections[$key]), ENT_QUOTES, 'UTF-8');
                $total += SciFlow_Profile::count_chars($sections[$key]);
            }
            $row[] = $total;
            $rows[] = $row;
        }

        $filename = ('program' === $type ? 'programa-final-' : 'resumos-') . wp_date('Y-m-d') . '.csv';
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel.
        fputcsv($out, SciFlow_Security::csv_row($header), ';', '"', '\\');
        foreach ($rows as $row) {
            fputcsv($out, SciFlow_Security::csv_row($row), ';', '"', '\\');
        }
        fclose($out);
        exit;
    }

    /**
     * URL of a CSV export.
     */
    public static function export_url($type = 'all')
    {
        return wp_nonce_url(admin_url('admin-post.php?action=sciflow_export_abstracts&type=' . ($type === 'program' ? 'program' : 'all')), 'sciflow_export_abstracts');
    }
}
