<?php
/**
 * Structured abstract submission (abstract_mode = structured).
 *
 * One endpoint handles drafts, first submission and the resubmission after
 * corrections. Rules come from SciFlow_Profile / settings:
 *  - sections introduction, methodology, results and conclusions, whose
 *    combined length (characters with spaces, without title, authors and
 *    keywords) must be within abstract_min_chars..abstract_max_chars;
 *  - 3 to 5 keywords;
 *  - up to max_authors authors, each with institutional affiliation;
 *  - at most submission_limit abstracts per first author (by e-mail);
 *  - thematic area, abstract language and preferred modality.
 */

if (!defined('ABSPATH')) {
    exit;
}

class SciFlow_Abstract_Submission
{
    private $status_manager;
    private $email;

    public function __construct(SciFlow_Status_Manager $status_manager, SciFlow_Email $email)
    {
        $this->status_manager = $status_manager;
        $this->email = $email;

        add_action('wp_ajax_sciflow_save_abstract', array($this, 'handle_save'));
        add_action('wp_ajax_sciflow_delete_draft', array($this, 'handle_delete_draft'));
    }

    // ─── Rules ───

    /**
     * Deadline (DateTime) of a setting, or null.
     */
    public static function deadline($key)
    {
        $value = (string) SciFlow_Settings::get($key, '');
        if ('' === $value) {
            return null;
        }
        try {
            return new DateTime($value, wp_timezone());
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Whether a deadline setting has passed.
     */
    public static function is_past($key)
    {
        $deadline = self::deadline($key);
        return $deadline && current_datetime() > $deadline;
    }

    /**
     * How the current user may edit a submission.
     *
     * @return string 'new' | 'draft' | 'correction' | '' (read-only)
     */
    public static function edit_mode($post_id, $user_id = 0)
    {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        if (!$user_id) {
            return '';
        }
        if (!$post_id) {
            return self::is_past('article_submission_deadline') ? '' : 'new';
        }
        if (!SciFlow_Security::is_author($post_id, $user_id)) {
            return '';
        }
        $status = get_post_meta($post_id, '_sciflow_status', true);
        if ('rascunho' === $status || '' === $status) {
            return self::is_past('article_submission_deadline') ? '' : 'draft';
        }
        if (in_array($status, array('em_correcao', 'aprovado_com_consideracoes'), true)) {
            return self::is_past('corrections_deadline') ? '' : 'correction';
        }
        return '';
    }

    /**
     * Abstracts already submitted with this first author (e-mail), excluding drafts.
     */
    public static function count_first_author($email, $post_type, $exclude_id = 0)
    {
        $email = strtolower(trim((string) $email));
        if ('' === $email) {
            return 0;
        }
        $query = new WP_Query(array(
            'post_type'      => $post_type,
            'post_status'    => array('publish', 'draft', 'pending', 'private'),
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'post__not_in'   => $exclude_id ? array((int) $exclude_id) : array(),
            'no_found_rows'  => true,
            'meta_query'     => array(
                'relation' => 'AND',
                array('key' => '_sciflow_first_author_email', 'value' => $email),
                array('key' => '_sciflow_status', 'value' => 'rascunho', 'compare' => '!='),
            ),
        ));
        return count($query->posts);
    }

    /**
     * Abstracts submitted by a user (submitter mode), excluding drafts.
     */
    public static function count_by_submitter($user_id, $post_type, $exclude_id = 0)
    {
        $query = new WP_Query(array(
            'post_type'      => $post_type,
            'post_status'    => array('publish', 'draft', 'pending', 'private'),
            'author'         => (int) $user_id,
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'post__not_in'   => $exclude_id ? array((int) $exclude_id) : array(),
            'no_found_rows'  => true,
            'meta_query'     => array(
                array('key' => '_sciflow_status', 'value' => 'rascunho', 'compare' => '!='),
            ),
        ));
        return count($query->posts);
    }

    private function contains_links($text)
    {
        return (bool) preg_match('/(https?:\/\/[^\s]+|www\.[^\s]+)/i', wp_strip_all_tags((string) $text));
    }

    // ─── Input ───

    /**
     * Read and sanitize the posted form.
     */
    private function read_input()
    {
        $max_authors = max(1, SciFlow_Profile::int('max_authors', 8));

        $authors = array();
        $raw_authors = isset($_POST['authors']) && is_array($_POST['authors']) ? wp_unslash($_POST['authors']) : array();
        foreach (array_values($raw_authors) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $author = array(
                'name'        => sanitize_text_field($raw['name'] ?? ''),
                'email'       => strtolower(sanitize_email($raw['email'] ?? '')),
                'institution' => sanitize_text_field($raw['institution'] ?? ''),
                'country'     => sanitize_text_field($raw['country'] ?? ''),
            );
            if ('' === implode('', $author)) {
                continue;
            }
            $authors[] = $author;
        }

        $sections = array();
        $raw_sections = isset($_POST['sections']) && is_array($_POST['sections']) ? wp_unslash($_POST['sections']) : array();
        foreach (SciFlow_Profile::SECTIONS as $key) {
            $sections[$key] = SciFlow_Profile::clean_section($raw_sections[$key] ?? '');
        }

        $keywords = array();
        foreach ((array) ($_POST['keywords'] ?? array()) as $kw) {
            $kw = trim(sanitize_text_field(wp_unslash($kw)));
            if ('' !== $kw) {
                $keywords[] = $kw;
            }
        }

        $language = sanitize_key(wp_unslash($_POST['language'] ?? ''));
        $modality = sanitize_key(wp_unslash($_POST['modality'] ?? ''));

        return array(
            'post_id'        => absint($_POST['post_id'] ?? 0),
            'mode'           => ('draft' === sanitize_key(wp_unslash($_POST['mode'] ?? ''))) ? 'draft' : 'submit',
            'event'          => sanitize_key(wp_unslash($_POST['event'] ?? '')),
            'language'       => in_array($language, SciFlow_Profile::LANGUAGES, true) ? $language : '',
            'area'           => sanitize_title(wp_unslash($_POST['area'] ?? '')),
            'modality'       => in_array($modality, SciFlow_Profile::MODALITIES, true) ? $modality : '',
            'title'          => trim(SciFlow_Status_Manager::sanitize_title(wp_unslash($_POST['title'] ?? ''))),
            'authors'        => $authors,
            'authors_over'   => count($authors) > $max_authors,
            'presenting'     => absint($_POST['presenting'] ?? 0),
            'sections'       => $sections,
            'keywords'       => $keywords,
            'consent'        => !empty($_POST['consent']),
            'author_message' => wp_kses_post(trim((string) wp_unslash($_POST['author_message'] ?? ''))),
        );
    }

    /**
     * Full validation (submission and resubmission).
     *
     * @return true|WP_Error
     */
    public function validate(array $in, $post_type, $post_id)
    {
        $errors = array();

        if ('' === $in['language']) {
            $errors[] = __('Selecione o idioma do resumo.', 'sciflow-wp');
        }
        $areas = SciFlow_Profile::areas();
        if ($areas && !isset($areas[$in['area']])) {
            $errors[] = __('Selecione a área temática.', 'sciflow-wp');
        }
        if (SciFlow_Profile::flag('modality_enabled') && '' === $in['modality']) {
            $errors[] = __('Indique a modalidade de apresentação preferida.', 'sciflow-wp');
        }

        $title_plain = trim(wp_strip_all_tags($in['title']));
        $title_max = SciFlow_Profile::int('title_max_chars', 180);
        if ('' === $title_plain) {
            $errors[] = __('Informe o título.', 'sciflow-wp');
        } elseif (mb_strlen($title_plain) > $title_max) {
            /* translators: %d: maximum characters */
            $errors[] = sprintf(__('O título deve ter no máximo %d caracteres.', 'sciflow-wp'), $title_max);
        }

        // Authors.
        $max_authors = SciFlow_Profile::int('max_authors', 8);
        if (empty($in['authors'])) {
            $errors[] = __('Informe ao menos o autor principal.', 'sciflow-wp');
        }
        if ($in['authors_over']) {
            /* translators: %d: maximum authors */
            $errors[] = sprintf(__('Máximo de %d autores por resumo, incluindo o autor principal.', 'sciflow-wp'), $max_authors);
        }
        $seen = array();
        foreach ($in['authors'] as $i => $author) {
            /* translators: %d: author position */
            $who = 0 === $i ? __('Autor principal', 'sciflow-wp') : sprintf(__('Autor %d', 'sciflow-wp'), $i + 1);
            if ('' === $author['name'] || '' === $author['institution'] || '' === $author['country']) {
                /* translators: %s: author label */
                $errors[] = sprintf(__('%s: preencha nome, afiliação institucional e país.', 'sciflow-wp'), $who);
            }
            if (!is_email($author['email'])) {
                /* translators: %s: author label */
                $errors[] = sprintf(__('%s: informe um e-mail válido.', 'sciflow-wp'), $who);
            } elseif (isset($seen[$author['email']])) {
                /* translators: %s: e-mail */
                $errors[] = sprintf(__('O e-mail %s aparece em mais de um autor.', 'sciflow-wp'), $author['email']);
            }
            $seen[$author['email']] = true;
            if ($this->contains_links($author['name'] . ' ' . $author['institution'])) {
                $errors[] = __('Os dados dos autores não podem conter links.', 'sciflow-wp');
            }
        }
        if ($in['presenting'] >= max(1, count($in['authors']))) {
            $errors[] = __('Selecione o autor apresentador.', 'sciflow-wp');
        }

        // Sections.
        $labels = SciFlow_Profile::section_labels();
        $total = 0;
        foreach (SciFlow_Profile::SECTIONS as $key) {
            $chars = SciFlow_Profile::count_chars($in['sections'][$key]);
            if (0 === $chars) {
                /* translators: %s: section name */
                $errors[] = sprintf(__('Preencha a seção "%s".', 'sciflow-wp'), $labels[$key]);
            }
            $total += $chars;
            if ($this->contains_links($in['sections'][$key])) {
                $errors[] = __('O resumo não pode conter links.', 'sciflow-wp');
            }
        }
        $min = SciFlow_Profile::int('abstract_min_chars', 3000);
        $max = SciFlow_Profile::int('abstract_max_chars', 4000);
        if ($total < $min || $total > $max) {
            $errors[] = sprintf(
                /* translators: 1: min, 2: max, 3: current */
                __('O resumo (introdução + metodologia + resultados + conclusões) deve ter entre %1$s e %2$s caracteres com espaços. Atual: %3$s.', 'sciflow-wp'),
                number_format_i18n($min),
                number_format_i18n($max),
                number_format_i18n($total)
            );
        }

        // Keywords.
        $kw_count = count($in['keywords']);
        if ($kw_count < 3 || $kw_count > 5) {
            $errors[] = __('Informe de 3 a 5 palavras-chave.', 'sciflow-wp');
        } elseif (count(array_unique(array_map('mb_strtolower', $in['keywords']))) !== $kw_count) {
            $errors[] = __('As palavras-chave não podem se repetir.', 'sciflow-wp');
        }
        foreach ($in['keywords'] as $kw) {
            if ($this->contains_links($kw)) {
                $errors[] = __('As palavras-chave não podem conter links.', 'sciflow-wp');
                break;
            }
        }
        if ($this->contains_links($in['title'])) {
            $errors[] = __('O título não pode conter links.', 'sciflow-wp');
        }

        if (!$in['consent']) {
            $errors[] = __('É preciso aceitar os termos de submissão.', 'sciflow-wp');
        }

        // Per-author limit.
        $limit = SciFlow_Profile::int('submission_limit', 2);
        if ($limit > 0 && !$errors) {
            if ('first_author' === SciFlow_Settings::get('submission_limit_mode', 'submitter')) {
                $first = $in['authors'][0]['email'];
                if (self::count_first_author($first, $post_type, $post_id) >= $limit) {
                    $errors[] = sprintf(
                        /* translators: 1: e-mail, 2: limit */
                        __('O autor principal (%1$s) já tem %2$d resumo(s) submetido(s) como primeiro autor, o máximo permitido.', 'sciflow-wp'),
                        $first,
                        $limit
                    );
                }
            } elseif (self::count_by_submitter(get_current_user_id(), $post_type, $post_id) >= $limit) {
                /* translators: %d: limit */
                $errors[] = sprintf(__('Você já atingiu o limite de %d resumos.', 'sciflow-wp'), $limit);
            }
        }

        $errors = array_values(array_unique($errors));
        if ($errors) {
            return new WP_Error('invalid_abstract', implode("\n", $errors), array('errors' => $errors));
        }
        return true;
    }

    // ─── Persistence ───

    /**
     * Store all fields of the abstract.
     */
    private function save_meta($post_id, array $in, $event)
    {
        $authors = $in['authors'];
        $first = $authors ? $authors[0] : array('name' => '', 'email' => '', 'institution' => '', 'country' => '');

        update_post_meta($post_id, '_sciflow_event', $event);
        update_post_meta($post_id, '_sciflow_language', $in['language']);
        update_post_meta($post_id, '_sciflow_knowledge_area', $in['area']);
        update_post_meta($post_id, '_sciflow_modality_pref', $in['modality']);
        update_post_meta($post_id, '_sciflow_keywords', $in['keywords']);
        update_post_meta($post_id, '_sciflow_sections', $in['sections']);
        update_post_meta($post_id, '_sciflow_authors', $authors);
        update_post_meta($post_id, '_sciflow_first_author_email', strtolower($first['email']));

        // Compatibility with exports, Anais and the original templates.
        update_post_meta($post_id, '_sciflow_main_author_name', $first['name']);
        update_post_meta($post_id, '_sciflow_main_author_instituicao', $first['institution']);
        update_post_meta($post_id, '_sciflow_main_author_email', $first['email']);
        $coauthors = array();
        foreach (array_slice($authors, 1) as $a) {
            $coauthors[] = array(
                'name'        => $a['name'],
                'email'       => $a['email'],
                'institution' => $a['institution'],
                'country'     => $a['country'],
                'telefone'    => '',
            );
        }
        update_post_meta($post_id, '_sciflow_coauthors', $coauthors);
        $presenting = min($in['presenting'], max(0, count($authors) - 1));
        update_post_meta($post_id, '_sciflow_presenting_author', 0 === $presenting ? 'main' : (string) ($presenting - 1));
        update_post_meta($post_id, '_sciflow_payment_status', 'confirmed');
    }

    /**
     * AJAX: save draft, submit or resubmit.
     */
    public function handle_save()
    {
        if (!check_ajax_referer('sciflow_nonce', 'nonce', false)) {
            wp_send_json_error(array('message' => __('Sessão expirada. Recarregue a página.', 'sciflow-wp')));
        }
        $user_id = get_current_user_id();
        if (!$user_id) {
            wp_send_json_error(array('message' => __('Você precisa estar logado.', 'sciflow-wp')));
        }

        $in = $this->read_input();
        $post_id = $in['post_id'];
        $mode = self::edit_mode($post_id, $user_id);

        // Only approved accounts start submissions (corrections stay open).
        if (in_array($mode, array('new', 'draft'), true) && !SciFlow_Account_Approval::can_submit($user_id)) {
            wp_send_json_error(array('message' => SciFlow_Account_Approval::locked_message($user_id)));
        }

        if ('' === $mode) {
            if ($post_id && !SciFlow_Security::is_author($post_id, $user_id)) {
                wp_send_json_error(array('message' => __('Você não tem permissão para editar este trabalho.', 'sciflow-wp')));
            }
            wp_send_json_error(array('message' => __('Este trabalho não pode ser editado agora (prazo encerrado ou etapa de avaliação).', 'sciflow-wp')));
        }

        // Event.
        if ($post_id) {
            $event = SciFlow_Status_Manager::get_event_from_post_type(get_post_type($post_id));
        } else {
            $enabled = SciFlow_Events::enabled();
            $event = isset($enabled[$in['event']]) ? $in['event'] : (1 === count($enabled) ? key($enabled) : '');
        }
        $post_type = SciFlow_Status_Manager::get_post_type_for_event($event);
        if (!$post_type) {
            wp_send_json_error(array('message' => __('Evento inválido.', 'sciflow-wp')));
        }

        $is_draft = 'draft' === $in['mode'] && 'correction' !== $mode;

        if ($is_draft) {
            if ($in['authors_over']) {
                $in['authors'] = array_slice($in['authors'], 0, SciFlow_Profile::int('max_authors', 8));
            }
        } else {
            $valid = $this->validate($in, $post_type, $post_id);
            if (is_wp_error($valid)) {
                $data = $valid->get_error_data();
                wp_send_json_error(array(
                    'message' => __('Revise os campos indicados:', 'sciflow-wp'),
                    'errors'  => isset($data['errors']) ? $data['errors'] : array($valid->get_error_message()),
                ));
            }
        }

        $title = '' !== $in['title'] ? $in['title'] : __('(sem título)', 'sciflow-wp');
        $post_data = array(
            'post_type'    => $post_type,
            'post_title'   => $title,
            'post_content' => SciFlow_Profile::compose_content($in['sections'], $in['language'] ? $in['language'] : 'pt'),
            'post_status'  => $is_draft ? 'draft' : 'publish',
        );

        if ($post_id) {
            $post_data['ID'] = $post_id;
            $result = wp_update_post($post_data, true);
        } else {
            $post_data['post_author'] = $user_id;
            $result = wp_insert_post($post_data, true);
        }
        if (is_wp_error($result) || !$result) {
            wp_send_json_error(array('message' => __('Não foi possível salvar. Tente novamente.', 'sciflow-wp')));
        }
        $post_id = (int) $result;

        if ('new' === $mode) {
            update_post_meta($post_id, '_sciflow_author_id', $user_id);
        }
        $this->save_meta($post_id, $in, $event);

        $dashboard = SciFlow_Pages::url('author_dashboard');

        if ($is_draft) {
            update_post_meta($post_id, '_sciflow_status', 'rascunho');
            wp_send_json_success(array(
                'message' => __('Rascunho salvo. Você pode continuar depois em "Meus trabalhos".', 'sciflow-wp'),
                'post_id' => $post_id,
                'draft'   => true,
            ));
        }

        if ('correction' === $mode) {
            $transition = $this->status_manager->transition($post_id, 'submetido_com_revisao');
            if (is_wp_error($transition)) {
                wp_send_json_error(array('message' => $transition->get_error_message()));
            }
            $editorial = new SciFlow_Editorial($this->status_manager, $this->email);
            $editorial->add_message($post_id, 'autor', __('O autor enviou a versão corrigida do resumo.', 'sciflow-wp'));
            if ('' !== $in['author_message']) {
                $editorial->add_message($post_id, 'autor', $in['author_message']);
            }
            $this->email->send_submission_confirmation($post_id);

            wp_send_json_success(array(
                'message'  => __('Versão corrigida enviada com sucesso!', 'sciflow-wp'),
                'post_id'  => $post_id,
                'redirect' => $dashboard,
            ));
        }

        // First submission (new or from draft).
        $old = get_post_meta($post_id, '_sciflow_status', true);
        update_post_meta($post_id, '_sciflow_status', 'submetido');
        update_post_meta($post_id, '_sciflow_submitted_at', current_time('mysql'));
        SciFlow_Status_Manager::get_visual_id($post_id);

        /** This action is documented in includes/workflow/class-sciflow-status-manager.php */
        do_action('sciflow_status_changed', $post_id, 'submetido', $old ? $old : 'rascunho');

        $this->email->send_new_submission($post_id, $event);
        $this->email->send_submission_confirmation($post_id);

        /** This action is documented in includes/workflow/class-sciflow-submission.php */
        do_action('sciflow_submission_created', $post_id, $event);

        wp_send_json_success(array(
            'message'  => __('Resumo submetido com sucesso! Você receberá a confirmação por e-mail.', 'sciflow-wp'),
            'post_id'  => $post_id,
            'redirect' => $dashboard,
        ));
    }

    /**
     * AJAX: delete one of the user's drafts.
     */
    public function handle_delete_draft()
    {
        if (!check_ajax_referer('sciflow_nonce', 'nonce', false)) {
            wp_send_json_error(array('message' => __('Sessão expirada. Recarregue a página.', 'sciflow-wp')));
        }
        $post_id = absint($_POST['post_id'] ?? 0);
        if (!$post_id || !SciFlow_Security::is_author($post_id) || 'rascunho' !== get_post_meta($post_id, '_sciflow_status', true)) {
            wp_send_json_error(array('message' => __('Somente rascunhos podem ser excluídos.', 'sciflow-wp')));
        }
        wp_trash_post($post_id);
        wp_send_json_success(array('message' => __('Rascunho excluído.', 'sciflow-wp')));
    }
}
