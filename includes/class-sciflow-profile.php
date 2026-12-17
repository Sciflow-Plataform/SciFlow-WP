<?php
/**
 * Submission profile.
 *
 * Central place for the configurable submission rules introduced in 1.3.0
 * (structured abstracts, author limits, modality, single correction round,
 * manual author enablement, reviewer languages). Every rule is a setting
 * whose default preserves the original Enfrute/Semco behaviour, so existing
 * installations are not affected until an administrator changes it or a
 * preset is applied.
 */

if (!defined('ABSPATH')) {
    exit;
}

class SciFlow_Profile
{
    /**
     * Sections of a structured abstract (stored keys, in order).
     */
    const SECTIONS = array('introducao', 'metodologia', 'resultados', 'conclusoes');

    /**
     * Abstract languages accepted by the system (stored codes).
     */
    const LANGUAGES = array('pt', 'es', 'en');

    /**
     * Presentation modalities (stored keys).
     */
    const MODALITIES = array('oral', 'poster');

    /**
     * Hooks that adapt generic labels to the active profile.
     */
    public static function init()
    {
        add_filter('sciflow_statuses', array(__CLASS__, 'filter_status_labels'));
        add_action('admin_post_sciflow_apply_preset', array(__CLASS__, 'handle_apply_preset'));
    }

    /**
     * admin-post: apply a preset from the settings screen.
     */
    public static function handle_apply_preset()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permissão insuficiente.', 'sciflow-wp'), 403);
        }
        check_admin_referer('sciflow_apply_preset');
        $preset = isset($_GET['preset']) ? sanitize_key(wp_unslash($_GET['preset'])) : '';
        self::apply_preset($preset);
        wp_safe_redirect(admin_url('admin.php?page=sciflow-settings&settings-updated=true#tab-submissao'));
        exit;
    }

    // ─── Generic accessors ───

    /**
     * Whether a boolean setting is on.
     */
    public static function flag($key)
    {
        return '1' === (string) SciFlow_Settings::get($key, '0');
    }

    /**
     * Integer setting.
     */
    public static function int($key, $default = 0)
    {
        $value = SciFlow_Settings::get($key, $default);
        return is_numeric($value) ? (int) $value : (int) $default;
    }

    /**
     * Whether abstracts are submitted as structured sections.
     */
    public static function is_structured()
    {
        return 'structured' === SciFlow_Settings::get('abstract_mode', 'single');
    }

    /**
     * Whether the poster upload/approval workflow is active.
     */
    public static function poster_workflow()
    {
        return self::flag('poster_workflow');
    }

    // ─── Sections ───

    /**
     * Section labels in the interface language.
     *
     * @return array<string,string>
     */
    public static function section_labels()
    {
        return array(
            'introducao'  => __('Introdução', 'sciflow-wp'),
            'metodologia' => __('Metodologia', 'sciflow-wp'),
            'resultados'  => __('Resultados', 'sciflow-wp'),
            'conclusoes'  => __('Conclusões', 'sciflow-wp'),
        );
    }

    /**
     * Section label in the language of the abstract (used when composing the
     * stored content, so the Anais show headings in the abstract's language).
     */
    public static function section_label_in($key, $lang)
    {
        $map = array(
            'pt' => array('introducao' => 'Introdução', 'metodologia' => 'Metodologia', 'resultados' => 'Resultados', 'conclusoes' => 'Conclusões'),
            'es' => array('introducao' => 'Introducción', 'metodologia' => 'Metodología', 'resultados' => 'Resultados', 'conclusoes' => 'Conclusiones'),
            'en' => array('introducao' => 'Introduction', 'metodologia' => 'Methodology', 'resultados' => 'Results', 'conclusoes' => 'Conclusions'),
        );
        $lang = isset($map[$lang]) ? $lang : 'pt';
        return isset($map[$lang][$key]) ? $map[$lang][$key] : $key;
    }

    /**
     * Allowed inline HTML inside a section (scientific names need italics).
     */
    public static function inline_tags()
    {
        return array(
            'i' => array(), 'em' => array(), 'b' => array(), 'strong' => array(),
            'sup' => array(), 'sub' => array(),
        );
    }

    /**
     * Clean a section: inline formatting only, single paragraph.
     */
    public static function clean_section($html)
    {
        $html = (string) $html;
        $html = preg_replace('#<br\s*/?>#i', ' ', $html);
        $html = preg_replace('#</p>\s*<p[^>]*>#i', ' ', $html);
        $html = wp_kses($html, self::inline_tags());
        $html = str_replace('&nbsp;', ' ', $html);
        $html = preg_replace('/[\s\x{00A0}]+/u', ' ', $html);
        return trim($html);
    }

    /**
     * Characters (with spaces) of a text, ignoring markup and collapsing
     * whitespace. The browser counter uses the same rule.
     */
    public static function count_chars($html)
    {
        $text = html_entity_decode(wp_strip_all_tags((string) $html), ENT_QUOTES, 'UTF-8');
        $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
        return mb_strlen($text);
    }

    /**
     * Compose the stored post content from the sections.
     *
     * @param array  $sections key => clean inline HTML.
     * @param string $lang     Abstract language.
     */
    public static function compose_content(array $sections, $lang)
    {
        $html = '';
        foreach (self::SECTIONS as $key) {
            if (empty($sections[$key])) {
                continue;
            }
            $html .= '<p class="sciflow-section sciflow-section--' . esc_attr($key) . '"><strong>'
                . esc_html(self::section_label_in($key, $lang)) . ':</strong> '
                . $sections[$key] . '</p>' . "\n";
        }
        return $html;
    }

    /**
     * Sections of a submission (empty strings when missing).
     *
     * @return array<string,string>
     */
    public static function get_sections($post_id)
    {
        $stored = get_post_meta($post_id, '_sciflow_sections', true);
        $stored = is_array($stored) ? $stored : array();
        $out = array();
        foreach (self::SECTIONS as $key) {
            $out[$key] = isset($stored[$key]) ? (string) $stored[$key] : '';
        }
        return $out;
    }

    // ─── Thematic areas ───

    /**
     * Thematic areas from the settings. One area per line, optionally with
     * translations: "Português | Español | English".
     *
     * @return array<string, array{pt:string, es:string, en:string}>
     */
    public static function areas()
    {
        $raw = trim((string) SciFlow_Settings::get('thematic_areas', ''));
        $areas = array();
        if ('' === $raw) {
            return $areas;
        }
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $parts = array_map('trim', explode('|', $line));
            if ('' === $parts[0]) {
                continue;
            }
            $key = sanitize_title($parts[0]);
            if ('' === $key || isset($areas[$key])) {
                continue;
            }
            $areas[$key] = array(
                'pt' => $parts[0],
                'es' => (isset($parts[1]) && '' !== $parts[1]) ? $parts[1] : $parts[0],
                'en' => (isset($parts[2]) && '' !== $parts[2]) ? $parts[2] : $parts[0],
            );
        }
        return $areas;
    }

    /**
     * Area label in the interface language (falls back to the stored value).
     */
    public static function area_label($key, $lang = null)
    {
        $areas = self::areas();
        if (!isset($areas[$key])) {
            return (string) $key;
        }
        $lang = $lang ? $lang : SciFlow_I18n::current_lang();
        return isset($areas[$key][$lang]) ? $areas[$key][$lang] : $areas[$key]['pt'];
    }

    // ─── Modality ───

    /**
     * Modality labels.
     */
    public static function modalities()
    {
        return array(
            'oral'   => __('Apresentação oral curta (15 min de exposição + 5 min de perguntas)', 'sciflow-wp'),
            'poster' => __('Pôster (90 × 120 cm, vertical)', 'sciflow-wp'),
        );
    }

    /**
     * Short modality label.
     */
    public static function modality_label($key)
    {
        $short = array(
            'oral'   => __('Oral', 'sciflow-wp'),
            'poster' => __('Pôster', 'sciflow-wp'),
        );
        return isset($short[$key]) ? $short[$key] : '—';
    }

    // ─── Languages ───

    /**
     * Abstract language labels.
     */
    public static function languages()
    {
        return array(
            'pt' => __('Português', 'sciflow-wp'),
            'es' => __('Espanhol', 'sciflow-wp'),
            'en' => __('Inglês', 'sciflow-wp'),
        );
    }

    /**
     * Languages a reviewer declared (stored codes).
     *
     * @return string[]
     */
    public static function reviewer_languages($user_id)
    {
        $langs = get_user_meta((int) $user_id, 'sciflow_review_languages', true);
        $langs = is_array($langs) ? $langs : array();
        return array_values(array_intersect(self::LANGUAGES, $langs));
    }

    // ─── Authors ───

    /**
     * Ordered author list of a submission. Structured submissions store it in
     * `_sciflow_authors`; older ones are rebuilt from main author + co-authors.
     *
     * @return array<int, array{name:string, email:string, institution:string, country:string}>
     */
    public static function get_authors($post_id)
    {
        $authors = get_post_meta($post_id, '_sciflow_authors', true);
        if (is_array($authors) && $authors) {
            return array_values($authors);
        }

        $list = array(array(
            'name'        => (string) get_post_meta($post_id, '_sciflow_main_author_name', true),
            'email'       => (string) get_post_meta($post_id, '_sciflow_main_author_email', true),
            'institution' => (string) get_post_meta($post_id, '_sciflow_main_author_instituicao', true),
            'country'     => '',
        ));
        $coauthors = get_post_meta($post_id, '_sciflow_coauthors', true);
        foreach ((array) $coauthors as $ca) {
            if (!is_array($ca) || empty($ca['name'])) {
                continue;
            }
            $list[] = array(
                'name'        => (string) $ca['name'],
                'email'       => (string) ($ca['email'] ?? ''),
                'institution' => (string) ($ca['institution'] ?? ''),
                'country'     => (string) ($ca['country'] ?? ''),
            );
        }
        return $list;
    }

    /**
     * Index of the presenting author in get_authors().
     */
    public static function presenting_index($post_id)
    {
        $value = get_post_meta($post_id, '_sciflow_presenting_author', true);
        if ('' === $value || 'main' === $value || null === $value) {
            return 0;
        }
        return is_numeric($value) ? ((int) $value + 1) : 0;
    }

    /**
     * Authors marked as registered in the congress (indexes in get_authors()).
     *
     * @return int[]
     */
    public static function registered_authors($post_id)
    {
        $list = get_post_meta($post_id, '_sciflow_registered_authors', true);
        return is_array($list) ? array_values(array_map('intval', $list)) : array();
    }

    /**
     * Whether at least one author of an accepted work is registered.
     */
    public static function is_enabled($post_id)
    {
        return '1' === (string) get_post_meta($post_id, '_sciflow_enabled', true);
    }

    /**
     * Accepted statuses (works that may enter the programme).
     */
    public static function accepted_statuses()
    {
        return array('aprovado', 'apto_publicacao', 'poster_enviado', 'poster_aprovado', 'poster_reenviado', 'confirmado');
    }

    // ─── Correction rounds ───

    /**
     * Whether the author may still receive a correction request.
     */
    public static function can_request_corrections($post_id)
    {
        $max = self::int('max_correction_rounds', 0);
        if ($max <= 0) {
            return true;
        }
        return (int) get_post_meta($post_id, '_sciflow_correction_rounds', true) < $max;
    }

    // ─── Labels ───

    /**
     * Status labels adapted to the profile (accept / accept with corrections
     * / reject, without the poster stage).
     */
    public static function filter_status_labels($statuses)
    {
        if (self::poster_workflow()) {
            return $statuses;
        }
        $statuses['submetido']             = __('Submetido', 'sciflow-wp');
        $statuses['em_avaliacao']          = __('Em avaliação', 'sciflow-wp');
        $statuses['aguardando_decisao']    = __('Aguardando validação da editora', 'sciflow-wp');
        $statuses['em_correcao']           = __('Aceito com correções (com o autor)', 'sciflow-wp');
        $statuses['submetido_com_revisao'] = __('Correções enviadas (aprovação final)', 'sciflow-wp');
        $statuses['aprovado']              = __('Aceito', 'sciflow-wp');
        $statuses['apto_publicacao']       = __('Aceito', 'sciflow-wp');
        $statuses['reprovado']             = __('Rejeitado', 'sciflow-wp');
        return $statuses;
    }

    // ─── Presets ───

    /**
     * Ready-made configurations.
     *
     * @return array<string, array{label:string, settings:array}>
     */
    public static function presets()
    {
        return array(
            'passion' => array(
                'label'    => 'Pasión Pasifloras (III Congresso Mundial 2027)',
                'settings' => array(
                    'abstract_mode'             => 'structured',
                    'abstract_min_chars'        => 3000,
                    'abstract_max_chars'        => 4000,
                    'title_max_chars'           => 250,
                    'max_authors'               => 8,
                    'submission_limit'          => 2,
                    'submission_limit_mode'     => 'first_author',
                    'modality_enabled'          => '1',
                    'review_scores'             => '0',
                    'max_correction_rounds'     => 1,
                    'poster_workflow'           => '0',
                    'notify_submitter_only'     => '1',
                    'manual_enablement'         => '1',
                    'reviewer_languages'        => '1',
                    'multilingual'              => '1',
                    'frontend_registration'     => '1',
                    'account_approval'          => 'manual',
                    'require_paid_registration' => '0',
                    'event_enfrute_enabled'     => '1',
                    'event_enfrute_label'       => 'Pasión Pasifloras',
                    'event_enfrute_full_label'  => 'III Congresso Mundial Pasión Pasifloras',
                    'event_semco_enabled'       => '0',
                    'organizer_name'            => 'Sociedade Brasileira de Fruticultura',
                    'article_submission_deadline' => '2027-02-28 23:59',
                    // Provisional list: replace with the axes approved by the Committee.
                    'thematic_areas'            => implode("\n", array(
                        'Recursos genéticos e melhoramento | Recursos genéticos y mejoramiento | Genetic resources and breeding',
                        'Fisiologia e manejo da cultura | Fisiología y manejo del cultivo | Crop physiology and management',
                        'Fitossanidade | Sanidad vegetal | Plant health',
                        'Pós-colheita, processamento e qualidade | Poscosecha, procesamiento y calidad | Postharvest, processing and quality',
                        'Socioeconomia, mercados e cadeias produtivas | Socioeconomía, mercados y cadenas productivas | Socioeconomics, markets and value chains',
                        'Outros temas | Otros temas | Other topics',
                    )),
                ),
            ),
        );
    }

    /**
     * Apply a preset. Only keys of the preset are written.
     *
     * @param string $name
     * @param bool   $only_missing Keep values the administrator already saved.
     * @return bool
     */
    public static function apply_preset($name, $only_missing = false)
    {
        $presets = self::presets();
        if (!isset($presets[$name])) {
            return false;
        }
        $values = $presets[$name]['settings'];
        if ($only_missing) {
            $stored = get_option(SciFlow_Settings::OPTION, array());
            $stored = is_array($stored) ? $stored : array();
            $values = array_diff_key($values, $stored);
        }
        if ($values) {
            SciFlow_Settings::update($values);
        }
        update_option('sciflow_profile_preset', $name, false);
        return true;
    }
}
