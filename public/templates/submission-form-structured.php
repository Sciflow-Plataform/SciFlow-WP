<?php
/**
 * Structured abstract form (abstract_mode = structured).
 *
 * Rendered by [sciflow_submission_form]. Saves through AJAX
 * (sciflow_save_abstract, see SciFlow_Abstract_Submission).
 */

if (!defined('ABSPATH')) {
    exit;
}

$sf_user = wp_get_current_user();
$sf_post_id = isset($_GET['edit_id']) ? absint($_GET['edit_id']) : 0;
$sf_post = $sf_post_id ? get_post($sf_post_id) : null;
if ($sf_post_id && (!$sf_post || !SciFlow_Security::is_submission($sf_post_id))) {
    $sf_post_id = 0;
    $sf_post = null;
}
$sf_mode = SciFlow_Abstract_Submission::edit_mode($sf_post_id);

if ('' === $sf_mode) {
    if ($sf_post_id && !SciFlow_Security::is_author($sf_post_id)) {
        echo '<div class="sciflow-notice sciflow-notice--error">' . esc_html__('Você não tem permissão para editar este trabalho.', 'sciflow-wp') . '</div>';
        return;
    }
    $sf_deadline = SciFlow_Abstract_Submission::deadline($sf_post_id && 'em_correcao' === get_post_meta($sf_post_id, '_sciflow_status', true) ? 'corrections_deadline' : 'article_submission_deadline');
    echo '<div class="sciflow-notice sciflow-notice--warning">';
    if ($sf_deadline && current_datetime() > $sf_deadline) {
        echo esc_html(sprintf(
            /* translators: %s: date */
            __('O prazo encerrou em %s.', 'sciflow-wp'),
            wp_date(get_option('date_format') . ' H:i', $sf_deadline->getTimestamp())
        ));
    } else {
        esc_html_e('Este trabalho já foi enviado e está em avaliação. Ele só pode ser editado se a editora solicitar correções.', 'sciflow-wp');
    }
    echo ' <a href="' . esc_url(SciFlow_Pages::url('author_dashboard')) . '">' . esc_html__('Ver meus trabalhos', 'sciflow-wp') . '</a></div>';
    return;
}

// Accounts awaiting approval cannot start submissions.
if (in_array($sf_mode, array('new', 'draft'), true) && !SciFlow_Account_Approval::can_submit()) {
    echo '<div class="sf-callout sf-callout--warning"><p>' . esc_html(SciFlow_Account_Approval::locked_message(get_current_user_id())) . '</p>'
        . '<p><a href="' . esc_url(SciFlow_Pages::url('author_dashboard')) . '">' . esc_html__('Ver meus trabalhos', 'sciflow-wp') . '</a></p></div>';
    return;
}

// Current values.
$sf_events     = SciFlow_Events::enabled();
$sf_event      = $sf_post ? get_post_meta($sf_post_id, '_sciflow_event', true) : (1 === count($sf_events) ? key($sf_events) : '');
$sf_language   = $sf_post ? get_post_meta($sf_post_id, '_sciflow_language', true) : SciFlow_I18n::current_lang();
$sf_area       = $sf_post ? get_post_meta($sf_post_id, '_sciflow_knowledge_area', true) : '';
$sf_modality   = $sf_post ? get_post_meta($sf_post_id, '_sciflow_modality_pref', true) : '';
$sf_title      = ($sf_post && __('(sem título)', 'sciflow-wp') !== $sf_post->post_title) ? $sf_post->post_title : '';
$sf_keywords   = $sf_post ? (array) get_post_meta($sf_post_id, '_sciflow_keywords', true) : array();
$sf_sections   = $sf_post ? SciFlow_Profile::get_sections($sf_post_id) : array_fill_keys(SciFlow_Profile::SECTIONS, '');
$sf_authors    = $sf_post ? SciFlow_Profile::get_authors($sf_post_id) : array();
$sf_presenting = $sf_post ? SciFlow_Profile::presenting_index($sf_post_id) : 0;
if (!$sf_authors) {
    $sf_authors = array(array(
        'name'        => $sf_user->display_name,
        'email'       => $sf_user->user_email,
        'institution' => (string) get_user_meta($sf_user->ID, 'sciflow_institution', true),
        'country'     => (string) get_user_meta($sf_user->ID, 'sciflow_country', true),
    ));
}

$sf_max_authors = max(1, SciFlow_Profile::int('max_authors', 8));
$sf_min_chars   = SciFlow_Profile::int('abstract_min_chars', 3000);
$sf_max_chars   = SciFlow_Profile::int('abstract_max_chars', 4000);
$sf_title_max   = SciFlow_Profile::int('title_max_chars', 180);
$sf_limit       = SciFlow_Profile::int('submission_limit', 2);
$sf_areas       = SciFlow_Profile::areas();
$sf_lang_ui     = SciFlow_I18n::current_lang();
$sf_labels      = SciFlow_Profile::section_labels();
$sf_deadline    = SciFlow_Abstract_Submission::deadline('correction' === $sf_mode ? 'corrections_deadline' : 'article_submission_deadline');

$sf_section_help = array(
    'introducao'  => __('Contexto, justificativa e objetivo do trabalho.', 'sciflow-wp'),
    'metodologia' => __('Material, local, delineamento e métodos de análise.', 'sciflow-wp'),
    'resultados'  => __('Principais resultados obtidos (sem tabelas ou figuras).', 'sciflow-wp'),
    'conclusoes'  => __('Conclusões apoiadas pelos resultados.', 'sciflow-wp'),
);

$sf_countries = array(
    __('Alemanha', 'sciflow-wp'), __('Argentina', 'sciflow-wp'), __('Austrália', 'sciflow-wp'), __('Bolívia', 'sciflow-wp'),
    __('Brasil', 'sciflow-wp'), __('Canadá', 'sciflow-wp'), __('Chile', 'sciflow-wp'), __('China', 'sciflow-wp'),
    __('Colômbia', 'sciflow-wp'), __('Costa Rica', 'sciflow-wp'), __('Cuba', 'sciflow-wp'), __('Equador', 'sciflow-wp'),
    __('El Salvador', 'sciflow-wp'), __('Espanha', 'sciflow-wp'), __('Estados Unidos', 'sciflow-wp'), __('França', 'sciflow-wp'),
    __('Guatemala', 'sciflow-wp'), __('Honduras', 'sciflow-wp'), __('Índia', 'sciflow-wp'), __('Itália', 'sciflow-wp'),
    __('Japão', 'sciflow-wp'), __('México', 'sciflow-wp'), __('Nicarágua', 'sciflow-wp'), __('Panamá', 'sciflow-wp'),
    __('Paraguai', 'sciflow-wp'), __('Peru', 'sciflow-wp'), __('Portugal', 'sciflow-wp'), __('Porto Rico', 'sciflow-wp'),
    __('Reino Unido', 'sciflow-wp'), __('República Dominicana', 'sciflow-wp'), __('África do Sul', 'sciflow-wp'),
    __('Uruguai', 'sciflow-wp'), __('Venezuela', 'sciflow-wp'),
);
sort($sf_countries);

$sf_consent = trim((string) SciFlow_Settings::get('lgpd_consent_text', ''));
if ('' === $sf_consent || SciFlow_I18n::enabled()) {
    $sf_consent = __('Declaro que todos os autores concordam com a submissão, que o trabalho é original e que li e aceito as normas do congresso. Autorizo o uso dos dados informados para a organização do evento e a publicação dos anais.', 'sciflow-wp');
}

wp_enqueue_style('sciflow-abstract');
wp_enqueue_script('sciflow-abstract');

// Editor feedback shown when correcting.
$sf_feedback = '';
if ('correction' === $sf_mode) {
    $sf_feedback = (string) get_post_meta($sf_post_id, '_sciflow_editorial_notes', true);
}
?>
<div class="sf-abstract" id="sf-abstract"
     data-min="<?php echo esc_attr($sf_min_chars); ?>"
     data-max="<?php echo esc_attr($sf_max_chars); ?>"
     data-title-max="<?php echo esc_attr($sf_title_max); ?>"
     data-max-authors="<?php echo esc_attr($sf_max_authors); ?>"
     data-mode="<?php echo esc_attr($sf_mode); ?>">

    <?php if ('correction' === $sf_mode) : ?>
        <div class="sf-callout sf-callout--warning">
            <h3 class="sf-callout__title"><?php esc_html_e('Correções solicitadas pela editora', 'sciflow-wp'); ?></h3>
            <?php if ('' !== trim(wp_strip_all_tags($sf_feedback))) : ?>
                <div class="sf-callout__body"><?php echo wp_kses_post(wpautop($sf_feedback)); ?></div>
            <?php endif; ?>
            <p class="sf-callout__note"><?php esc_html_e('Há uma única rodada de correções. Revise o resumo e envie a versão corrigida.', 'sciflow-wp'); ?></p>
        </div>
    <?php else : ?>
        <div class="sf-callout">
            <ul class="sf-rules">
                <li><?php echo esc_html(sprintf(
                    /* translators: 1: min chars, 2: max chars */
                    __('Resumo entre %1$s e %2$s caracteres com espaços (sem contar título, autores e palavras-chave), estruturado em introdução, metodologia, resultados e conclusões.', 'sciflow-wp'),
                    number_format_i18n($sf_min_chars),
                    number_format_i18n($sf_max_chars)
                )); ?></li>
                <li><?php echo esc_html(sprintf(
                    /* translators: %d: max authors */
                    __('Até %d autores, incluindo o autor principal, cada um com sua afiliação institucional.', 'sciflow-wp'),
                    $sf_max_authors
                )); ?></li>
                <?php if ($sf_limit > 0) : ?>
                    <li><?php echo esc_html(sprintf(
                        /* translators: %d: limit */
                        _n('No máximo %d resumo por pessoa como primeiro autor.', 'No máximo %d resumos por pessoa como primeiro autor.', $sf_limit, 'sciflow-wp'),
                        $sf_limit
                    )); ?></li>
                <?php endif; ?>
                <li><?php esc_html_e('3 a 5 palavras-chave. Resumos em português, espanhol ou inglês.', 'sciflow-wp'); ?></li>
                <?php if ($sf_deadline) : ?>
                    <li><strong><?php echo esc_html(sprintf(
                        /* translators: %s: date */
                        __('Prazo de envio: %s', 'sciflow-wp'),
                        wp_date(get_option('date_format') . ' H:i', $sf_deadline->getTimestamp())
                    )); ?></strong></li>
                <?php endif; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="sf-errors" id="sf-errors" role="alert" hidden></div>
    <div class="sf-toast" id="sf-toast" role="status" hidden></div>

    <form id="sf-abstract-form" class="sf-form" novalidate>
        <input type="hidden" name="post_id" id="sf-post-id" value="<?php echo esc_attr($sf_post_id); ?>">
        <input type="hidden" name="event" value="<?php echo esc_attr($sf_event); ?>">

        <?php if (count($sf_events) > 1 && !$sf_post_id) : ?>
            <div class="sf-field">
                <label class="sf-label" for="sf-event"><?php esc_html_e('Evento', 'sciflow-wp'); ?> <span class="sf-req">*</span></label>
                <select id="sf-event" name="event" class="sf-input" required>
                    <?php foreach ($sf_events as $slug => $ev) : ?>
                        <option value="<?php echo esc_attr($slug); ?>" <?php selected($sf_event, $slug); ?>><?php echo esc_html($ev['full_label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <fieldset class="sf-card">
            <legend class="sf-card__title"><span class="sf-step">1</span> <?php esc_html_e('Classificação', 'sciflow-wp'); ?></legend>
            <div class="sf-grid sf-grid--2">
                <div class="sf-field">
                    <label class="sf-label" for="sf-language"><?php esc_html_e('Idioma do resumo', 'sciflow-wp'); ?> <span class="sf-req">*</span></label>
                    <select id="sf-language" name="language" class="sf-input" required>
                        <option value=""><?php esc_html_e('Selecione', 'sciflow-wp'); ?></option>
                        <?php foreach (SciFlow_Profile::languages() as $code => $label) : ?>
                            <option value="<?php echo esc_attr($code); ?>" <?php selected($sf_language, $code); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($sf_areas) : ?>
                    <div class="sf-field">
                        <label class="sf-label" for="sf-area"><?php esc_html_e('Área temática', 'sciflow-wp'); ?> <span class="sf-req">*</span></label>
                        <select id="sf-area" name="area" class="sf-input" required>
                            <option value=""><?php esc_html_e('Selecione', 'sciflow-wp'); ?></option>
                            <?php foreach ($sf_areas as $key => $labels) : ?>
                                <option value="<?php echo esc_attr($key); ?>" <?php selected($sf_area, $key); ?>><?php echo esc_html($labels[$sf_lang_ui]); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (SciFlow_Profile::flag('modality_enabled')) : ?>
                <div class="sf-field">
                    <span class="sf-label"><?php esc_html_e('Modalidade de apresentação preferida', 'sciflow-wp'); ?> <span class="sf-req">*</span></span>
                    <div class="sf-choices">
                        <?php foreach (SciFlow_Profile::modalities() as $key => $label) : ?>
                            <label class="sf-choice">
                                <input type="radio" name="modality" value="<?php echo esc_attr($key); ?>" <?php checked($sf_modality, $key); ?> required>
                                <span class="sf-choice__body">
                                    <strong><?php echo esc_html(SciFlow_Profile::modality_label($key)); ?></strong>
                                    <small><?php echo esc_html($label); ?></small>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="sf-help"><?php esc_html_e('O Comitê Científico decide a modalidade final.', 'sciflow-wp'); ?></p>
                </div>
            <?php endif; ?>
        </fieldset>

        <fieldset class="sf-card">
            <legend class="sf-card__title"><span class="sf-step">2</span> <?php esc_html_e('Título', 'sciflow-wp'); ?></legend>
            <div class="sf-field">
                <div class="sf-label-row">
                    <label class="sf-label" for="sf-title"><?php esc_html_e('Título do trabalho', 'sciflow-wp'); ?> <span class="sf-req">*</span></label>
                    <button type="button" class="sf-btn-mini" id="sf-title-italic" title="<?php esc_attr_e('Itálico (selecione o texto)', 'sciflow-wp'); ?>"><em>I</em></button>
                </div>
                <input type="text" id="sf-title" name="title" class="sf-input" value="<?php echo esc_attr($sf_title); ?>" required
                       placeholder="<?php esc_attr_e('Use itálico para nomes científicos, ex.: Passiflora edulis', 'sciflow-wp'); ?>">
                <div class="sf-counter" id="sf-title-counter"><span data-count>0</span> / <?php echo esc_html($sf_title_max); ?></div>
            </div>
        </fieldset>

        <fieldset class="sf-card">
            <legend class="sf-card__title"><span class="sf-step">3</span> <?php esc_html_e('Autores', 'sciflow-wp'); ?></legend>
            <p class="sf-help"><?php echo esc_html(sprintf(
                /* translators: %d: max authors */
                __('Informe os autores na ordem de publicação (até %d). O primeiro é o autor principal. Marque quem apresentará o trabalho.', 'sciflow-wp'),
                $sf_max_authors
            )); ?></p>

            <div id="sf-authors" class="sf-authors">
                <?php foreach ($sf_authors as $i => $author) : ?>
                    <div class="sf-author" data-author>
                        <div class="sf-author__head">
                            <span class="sf-author__label" data-author-label></span>
                            <span class="sf-author__tools">
                                <label class="sf-presenting"><input type="radio" name="presenting" value="<?php echo esc_attr($i); ?>" <?php checked($sf_presenting, $i); ?>> <?php esc_html_e('Apresentador', 'sciflow-wp'); ?></label>
                                <button type="button" class="sf-icon-btn" data-move="up" title="<?php esc_attr_e('Subir', 'sciflow-wp'); ?>" aria-label="<?php esc_attr_e('Subir', 'sciflow-wp'); ?>">↑</button>
                                <button type="button" class="sf-icon-btn" data-move="down" title="<?php esc_attr_e('Descer', 'sciflow-wp'); ?>" aria-label="<?php esc_attr_e('Descer', 'sciflow-wp'); ?>">↓</button>
                                <button type="button" class="sf-icon-btn sf-icon-btn--danger" data-remove title="<?php esc_attr_e('Remover', 'sciflow-wp'); ?>" aria-label="<?php esc_attr_e('Remover', 'sciflow-wp'); ?>">×</button>
                            </span>
                        </div>
                        <div class="sf-grid sf-grid--2">
                            <input type="text" class="sf-input" data-field="name" value="<?php echo esc_attr($author['name']); ?>" placeholder="<?php esc_attr_e('Nome completo *', 'sciflow-wp'); ?>" required>
                            <input type="email" class="sf-input" data-field="email" value="<?php echo esc_attr($author['email']); ?>" placeholder="<?php esc_attr_e('E-mail *', 'sciflow-wp'); ?>" required>
                            <input type="text" class="sf-input" data-field="institution" value="<?php echo esc_attr($author['institution']); ?>" placeholder="<?php esc_attr_e('Afiliação institucional *', 'sciflow-wp'); ?>" required>
                            <input type="text" class="sf-input" data-field="country" value="<?php echo esc_attr($author['country'] ?? ''); ?>" placeholder="<?php esc_attr_e('País *', 'sciflow-wp'); ?>" list="sf-countries" required>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <datalist id="sf-countries">
                <?php foreach ($sf_countries as $country) : ?>
                    <option value="<?php echo esc_attr($country); ?>"></option>
                <?php endforeach; ?>
            </datalist>
            <button type="button" class="sf-btn sf-btn--ghost" id="sf-add-author">+ <?php esc_html_e('Adicionar autor', 'sciflow-wp'); ?></button>
            <span class="sf-help" id="sf-authors-count"></span>
        </fieldset>

        <fieldset class="sf-card">
            <legend class="sf-card__title"><span class="sf-step">4</span> <?php esc_html_e('Resumo', 'sciflow-wp'); ?></legend>
            <p class="sf-help"><?php esc_html_e('Use o botão I para nomes científicos em itálico. Não inclua tabelas, figuras, referências ou links.', 'sciflow-wp'); ?></p>

            <?php foreach (SciFlow_Profile::SECTIONS as $key) : ?>
                <div class="sf-field sf-section" data-section="<?php echo esc_attr($key); ?>">
                    <div class="sf-label-row">
                        <label class="sf-label" for="sciflow_section_<?php echo esc_attr($key); ?>"><?php echo esc_html($sf_labels[$key]); ?> <span class="sf-req">*</span></label>
                        <span class="sf-counter sf-counter--inline" data-section-count>0</span>
                    </div>
                    <p class="sf-help"><?php echo esc_html($sf_section_help[$key]); ?></p>
                    <?php
                    wp_editor($sf_sections[$key], 'sciflow_section_' . $key, array(
                        'textarea_name' => 'sections[' . $key . ']',
                        'textarea_rows' => 6,
                        'media_buttons' => false,
                        'quicktags'     => false,
                        'tinymce'       => array(
                            'toolbar1'          => 'italic,bold,superscript,subscript,undo,redo',
                            'toolbar2'          => '',
                            'menubar'           => false,
                            'statusbar'         => false,
                            'forced_root_block' => false,
                            'paste_as_text'     => false,
                            'valid_elements'    => 'i,em,b,strong,sup,sub',
                            'height'            => 170,
                            'content_style'     => "body{font-family:'Hanken Grotesk',-apple-system,'Segoe UI',Roboto,Arial,sans-serif;font-size:15px;line-height:1.6;color:#1e1730;margin:10px 12px}",
                            'setup'             => 'function(ed){ed.on("keydown",function(e){if(e.keyCode===13){e.preventDefault();return false;}});ed.on("PastePreProcess",function(e){e.content=e.content.replace(/<br\s*\/?>/gi," ").replace(/<\/p>\s*<p[^>]*>/gi," ").replace(/<\/?p[^>]*>/gi," ");});ed.on("init keyup change input SetContent Undo Redo",function(){if(window.jQuery){jQuery(document).trigger("sciflow-section-change");}});}',
                        ),
                    ));
                    ?>
                </div>
            <?php endforeach; ?>

            <div class="sf-total" id="sf-total">
                <div class="sf-total__bar"><span class="sf-total__fill" id="sf-total-fill"></span></div>
                <div class="sf-total__text">
                    <strong id="sf-total-count">0</strong>
                    <?php echo esc_html(sprintf(
                        /* translators: 1: min, 2: max */
                        __('caracteres com espaços (mínimo %1$s, máximo %2$s)', 'sciflow-wp'),
                        number_format_i18n($sf_min_chars),
                        number_format_i18n($sf_max_chars)
                    )); ?>
                    <span id="sf-total-state" class="sf-total__state"></span>
                </div>
            </div>
        </fieldset>

        <fieldset class="sf-card">
            <legend class="sf-card__title"><span class="sf-step">5</span> <?php esc_html_e('Palavras-chave', 'sciflow-wp'); ?></legend>
            <p class="sf-help"><?php esc_html_e('De 3 a 5, diferentes das palavras do título.', 'sciflow-wp'); ?></p>
            <div class="sf-grid sf-grid--5">
                <?php for ($k = 0; $k < 5; $k++) : ?>
                    <input type="text" name="keywords[]" class="sf-input sf-keyword" value="<?php echo esc_attr($sf_keywords[$k] ?? ''); ?>"
                           placeholder="<?php echo esc_attr(sprintf(__('Palavra-chave %d', 'sciflow-wp'), $k + 1) . ($k < 3 ? ' *' : '')); ?>" <?php echo $k < 3 ? 'required' : ''; ?>>
                <?php endfor; ?>
            </div>
        </fieldset>

        <?php if ('correction' === $sf_mode) : ?>
            <fieldset class="sf-card">
                <legend class="sf-card__title"><span class="sf-step">6</span> <?php esc_html_e('Mensagem à editora (opcional)', 'sciflow-wp'); ?></legend>
                <textarea name="author_message" class="sf-input" rows="4" placeholder="<?php esc_attr_e('Explique brevemente as alterações feitas.', 'sciflow-wp'); ?>"></textarea>
            </fieldset>
        <?php endif; ?>

        <div class="sf-consent">
            <label><input type="checkbox" name="consent" value="1" required> <span><?php echo wp_kses_post($sf_consent); ?></span></label>
        </div>

        <div class="sf-actions">
            <?php if ('correction' !== $sf_mode) : ?>
                <button type="button" class="sf-btn sf-btn--secondary" id="sf-save-draft"><?php esc_html_e('Salvar rascunho', 'sciflow-wp'); ?></button>
            <?php endif; ?>
            <button type="submit" class="sf-btn sf-btn--primary" id="sf-review">
                <?php echo 'correction' === $sf_mode ? esc_html__('Revisar e enviar correção', 'sciflow-wp') : esc_html__('Revisar e submeter', 'sciflow-wp'); ?>
            </button>
        </div>
    </form>

    <div class="sf-modal" id="sf-preview" hidden>
        <div class="sf-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="sf-preview-title">
            <h2 class="sf-modal__title" id="sf-preview-title"><?php esc_html_e('Confira antes de enviar', 'sciflow-wp'); ?></h2>
            <div class="sf-modal__body" id="sf-preview-body"></div>
            <div class="sf-actions">
                <button type="button" class="sf-btn sf-btn--secondary" id="sf-preview-back"><?php esc_html_e('Voltar e editar', 'sciflow-wp'); ?></button>
                <button type="button" class="sf-btn sf-btn--primary" id="sf-preview-confirm"><?php esc_html_e('Confirmar envio', 'sciflow-wp'); ?></button>
            </div>
        </div>
    </div>
</div>
