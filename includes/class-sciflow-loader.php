<?php
/**
 * Central loader – registers all hooks, filters, and shortcodes.
 */

if (!defined('ABSPATH')) {
    exit;
}

class SciFlow_Loader
{

    /**
     * Module instances.
     */
    private $enfrute_cpt;
    private $semco_cpt;
    private $palestra_cpt;
    private $meta;
    private $status_manager;
    private $submission;
    private $review;
    private $editorial;
    private $ranking;
    private $email;
    private $shortcodes;
    private $ajax;
    private $admin;
    private $import_export;
    private $poster_upload;
    private $payment;
    private $woocommerce;
    private $access;
    private $redirection;
    private $templates;
    private $certificates;
    private $abstracts;
    private $editor_actions;
    private $account;

    /**
     * Instantiate all modules and register hooks.
     */
    public function run()
    {
        // Load text domain.
        load_plugin_textdomain('sciflow-wp', false, dirname(SCIFLOW_BASENAME) . '/languages');

        // Post types.
        $this->enfrute_cpt = new SciFlow_Enfrute_CPT();
        $this->semco_cpt = new SciFlow_Semco_CPT();
        $this->palestra_cpt = new SciFlow_Palestra_CPT();

        // Meta fields.
        $this->meta = new SciFlow_Meta();

        // WooCommerce must exist before the modules that depend on it.
        if (class_exists('WooCommerce')) {
            $this->woocommerce = new SciFlow_WooCommerce();
        }

        // Workflow.
        $this->status_manager = new SciFlow_Status_Manager();
        $this->email = new SciFlow_Email();
        $this->submission = new SciFlow_Submission($this->status_manager, $this->email, $this->woocommerce);
        $this->review = new SciFlow_Review($this->status_manager, $this->email);
        $this->editorial = new SciFlow_Editorial($this->status_manager, $this->email);

        // Structured abstracts, editorial panel actions and front-end account (1.3.0).
        $this->abstracts = new SciFlow_Abstract_Submission($this->status_manager, $this->email);
        $this->editor_actions = new SciFlow_Editor_Actions();
        $this->account = new SciFlow_Account();
        new SciFlow_Account_Approval();

        // Ranking.
        $this->ranking = new SciFlow_Ranking();

        // Poster upload.
        $this->poster_upload = new SciFlow_Poster_Upload($this->status_manager, $this->email);

        // Payment.
        $this->payment = new SciFlow_PayGo_Gateway();

        // Certificates.
        $this->certificates = new SciFlow_Certificates();

        // Frontend.
        $this->shortcodes = new SciFlow_Shortcodes(
            $this->submission,
            $this->review,
            $this->editorial,
            $this->ranking,
            $this->poster_upload,
            $this->payment,
            $this->woocommerce
        );
        $this->ajax = new SciFlow_Ajax_Handler(
            $this->submission,
            $this->review,
            $this->editorial,
            $this->poster_upload,
            $this->payment,
            $this->woocommerce
        );

        // Admin.
        if (is_admin()) {
            $this->import_export = new SciFlow_Import_Export();
            $this->admin = new SciFlow_Admin($this->payment);
            $this->access = new SciFlow_Access();
        }

        // Setup screen, diagnostics and onboarding.
        if (is_admin()) {
            new SciFlow_Admin_Setup();
            new SciFlow_Setup_Wizard();
            SciFlow_Branding_Admin::init();
            SciFlow_Admin_UI::init();
            add_action('update_option_sciflow_settings', array('SciFlow_Admin_UI', 'flush_status'));
        }

        // Redirection logic.
        $this->redirection = new SciFlow_Redirection($this->woocommerce);

        // Page templates.
        $this->templates = new SciFlow_Templates();

        // Enqueue assets.
        add_action('wp_enqueue_scripts', array($this, 'enqueue_public_assets'));

        // Register REST routes for payment webhook.
        add_action('rest_api_init', array($this->payment, 'register_routes'));

        // Email notifications.
        add_action('sciflow_status_changed', array($this->email, 'send_status_change_to_editor'), 10, 3);

        // Cron for confirmation deadline.
        add_action('sciflow_check_confirmation_deadlines', array($this->ranking, 'check_deadlines'));

        // Cron for corrections deadline.
        add_action('sciflow_check_corrections_deadlines', array($this->status_manager, 'check_corrections_deadlines'));

        // Cron for poster deadline.
        add_action('sciflow_check_poster_deadlines', array($this->status_manager, 'check_poster_deadlines'));
    }

    /**
     * Enqueue public-facing CSS and JS.
     */
    public function enqueue_public_assets()
    {
        wp_enqueue_style(
            'sciflow-public',
            SCIFLOW_URL . 'public/css/sciflow-public.css',
            array('sciflow-brand'),
            SCIFLOW_VERSION
        );

        wp_enqueue_style(
            'bootstrap-icons',
            SCIFLOW_URL . 'public/vendor/bootstrap-icons/bootstrap-icons.min.css',
            array(),
            '1.11.3'
        );

        wp_enqueue_script(
            'sciflow-public',
            SCIFLOW_URL . 'public/js/sciflow-public.js',
            array('jquery'),
            SCIFLOW_VERSION,
            true
        );

        wp_enqueue_script(
            'jquery-mask',
            SCIFLOW_URL . 'public/vendor/jquery-mask/jquery.mask.min.js',
            array('jquery'),
            '1.14.16',
            true
        );

        // Structured abstract form and workflow panels (enqueued by the templates that use them).
        wp_register_style('sciflow-abstract', SCIFLOW_URL . 'public/css/sciflow-abstract.css', array('sciflow-brand'), SCIFLOW_VERSION);
        wp_register_script('sciflow-abstract', SCIFLOW_URL . 'public/js/sciflow-abstract.js', array('jquery'), SCIFLOW_VERSION, true);
        wp_localize_script('sciflow-abstract', 'sciflowAbstract', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('sciflow_nonce'),
            'locale'   => str_replace('_', '-', determine_locale()),
            'strings'  => array(
                'first_author'     => __('Autor principal', 'sciflow-wp'),
                /* translators: %d: author position */
                'author_n'         => __('Autor %d', 'sciflow-wp'),
                /* translators: 1: authors, 2: max */
                'authors_count'    => __('%1$d de %2$d autores', 'sciflow-wp'),
                /* translators: %s: characters */
                'short'            => __('Faltam %s caracteres', 'sciflow-wp'),
                /* translators: %s: characters */
                'over'             => __('Excedeu em %s caracteres', 'sciflow-wp'),
                'ok'               => __('Dentro do limite', 'sciflow-wp'),
                'select_italic'    => __('Selecione o texto que deve ficar em itálico.', 'sciflow-wp'),
                'saving'           => __('Enviando...', 'sciflow-wp'),
                'error'            => __('Não foi possível salvar.', 'sciflow-wp'),
                'connection'       => __('Erro de conexão. Tente novamente.', 'sciflow-wp'),
                'fix_fields'       => __('Revise os campos indicados:', 'sciflow-wp'),
                'err_language'     => __('Selecione o idioma do resumo.', 'sciflow-wp'),
                'err_area'         => __('Selecione a área temática.', 'sciflow-wp'),
                'err_modality'     => __('Indique a modalidade de apresentação preferida.', 'sciflow-wp'),
                'err_title'        => __('Informe o título.', 'sciflow-wp'),
                /* translators: %d: maximum characters */
                'err_title_max'    => __('O título deve ter no máximo %d caracteres.', 'sciflow-wp'),
                /* translators: %s: author label */
                'err_author'       => __('%s: preencha nome, e-mail válido (sem repetir), afiliação institucional e país.', 'sciflow-wp'),
                /* translators: %s: section name */
                'err_section'      => __('Preencha a seção "%s".', 'sciflow-wp'),
                /* translators: 1: min, 2: max, 3: current */
                'err_total'        => __('O resumo (introdução + metodologia + resultados + conclusões) deve ter entre %1$s e %2$s caracteres com espaços. Atual: %3$s.', 'sciflow-wp'),
                'err_keywords'     => __('Informe de 3 a 5 palavras-chave.', 'sciflow-wp'),
                'err_keywords_dup' => __('As palavras-chave não podem se repetir.', 'sciflow-wp'),
                'err_consent'      => __('É preciso aceitar os termos de submissão.', 'sciflow-wp'),
                'language'         => __('Idioma', 'sciflow-wp'),
                'area'             => __('Área temática', 'sciflow-wp'),
                'modality'         => __('Modalidade preferida', 'sciflow-wp'),
                'presenter'        => __('Apresentador', 'sciflow-wp'),
                'keywords'         => __('Palavras-chave', 'sciflow-wp'),
                /* translators: %s: characters */
                'chars_total'      => __('Total do resumo: %s caracteres com espaços.', 'sciflow-wp'),
            ),
        ));

        wp_register_script('sciflow-workflow', SCIFLOW_URL . 'public/js/sciflow-workflow.js', array('jquery'), SCIFLOW_VERSION, true);
        wp_localize_script('sciflow-workflow', 'sciflowWorkflow', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('sciflow_nonce'),
            'account_nonce' => wp_create_nonce(SciFlow_Account::NONCE),
            'strings'  => array(
                'saving'       => __('Salvando...', 'sciflow-wp'),
                'connection'   => __('Erro de conexão. Tente novamente.', 'sciflow-wp'),
                'confirm'      => __('Confirma esta ação?', 'sciflow-wp'),
                'confirm_decision' => __('Confirma a decisão? O autor será notificado por e-mail.', 'sciflow-wp'),
                'confirm_delete'   => __('Excluir este rascunho? Esta ação não pode ser desfeita.', 'sciflow-wp'),
                'pick_reviewer'    => __('Selecione um revisor.', 'sciflow-wp'),
                'language_warning' => __('Atenção: este revisor não indicou o idioma do resumo. Deseja designá-lo mesmo assim?', 'sciflow-wp'),
            ),
        ));

        wp_localize_script('sciflow-public', 'sciflow_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('sciflow_nonce'),
            'strings' => array(
                'char_count' => __('Caracteres: %d / %d', 'sciflow-wp'),
                'char_over' => __('Limite de caracteres excedido!', 'sciflow-wp'),
                'submitting' => __('Enviando...', 'sciflow-wp'),
                'upload_error' => __('Erro no upload. Verifique o arquivo.', 'sciflow-wp'),
                'confirm_submit' => __('Confirma a submissão do trabalho?', 'sciflow-wp'),
            ),
        ));
    }
}
