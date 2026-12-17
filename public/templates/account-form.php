<?php
/**
 * [sciflow_account] — sign in / create account.
 */

if (!defined('ABSPATH')) {
    exit;
}

wp_enqueue_style('sciflow-abstract');
wp_enqueue_script('sciflow-workflow');

$sf_redirect = isset($_GET['redirect_to']) ? esc_url_raw(wp_unslash($_GET['redirect_to'])) : '';
if ($sf_redirect && !wp_validate_redirect($sf_redirect, false)) {
    $sf_redirect = '';
}

if (is_user_logged_in()) {
    $sf_user = wp_get_current_user();
    echo '<div class="sf-account sf-account--logged">';
    echo '<p>' . esc_html(sprintf(
        /* translators: %s: user name */
        __('Você está conectado como %s.', 'sciflow-wp'),
        $sf_user->display_name
    )) . '</p>';
    echo '<p class="sf-actions"><a class="sf-btn sf-btn--primary" href="' . esc_url(SciFlow_Account::redirect_for($sf_user)) . '">' . esc_html__('Ir para o meu painel', 'sciflow-wp') . '</a> ';
    echo '<a class="sf-btn sf-btn--secondary" href="' . esc_url(wp_logout_url(home_url('/'))) . '">' . esc_html__('Sair', 'sciflow-wp') . '</a></p>';
    echo '</div>';
    return;
}

$sf_can_register = SciFlow_Account::enabled();
$sf_tab = ($sf_can_register && isset($_GET['tab']) && 'register' === $_GET['tab']) ? 'register' : 'login';
$sf_privacy_url = get_privacy_policy_url();
?>
<div class="sf-account" data-sf-account>
    <?php if ($sf_can_register) : ?>
        <div class="sf-tabs" role="tablist">
            <button type="button" class="sf-tab <?php echo 'login' === $sf_tab ? 'is-active' : ''; ?>" data-tab="login" role="tab" aria-selected="<?php echo 'login' === $sf_tab ? 'true' : 'false'; ?>"><?php esc_html_e('Entrar', 'sciflow-wp'); ?></button>
            <button type="button" class="sf-tab <?php echo 'register' === $sf_tab ? 'is-active' : ''; ?>" data-tab="register" role="tab" aria-selected="<?php echo 'register' === $sf_tab ? 'true' : 'false'; ?>"><?php esc_html_e('Criar conta', 'sciflow-wp'); ?></button>
        </div>
    <?php endif; ?>

    <div class="sf-toast sf-toast--inline" data-sf-message role="alert" hidden></div>

    <form class="sf-form sf-account__panel" data-panel="login" data-sf-ajax="sciflow_login" data-sf-nonce="account" <?php echo 'login' === $sf_tab ? '' : 'hidden'; ?>>
        <input type="hidden" name="redirect_to" value="<?php echo esc_attr($sf_redirect); ?>">
        <div class="sf-field">
            <label class="sf-label" for="sf-login-email"><?php esc_html_e('E-mail', 'sciflow-wp'); ?></label>
            <input type="text" id="sf-login-email" name="login" class="sf-input" autocomplete="username" required>
        </div>
        <div class="sf-field">
            <label class="sf-label" for="sf-login-pass"><?php esc_html_e('Senha', 'sciflow-wp'); ?></label>
            <input type="password" id="sf-login-pass" name="password" class="sf-input" autocomplete="current-password" required>
        </div>
        <div class="sf-field sf-field--inline">
            <label><input type="checkbox" name="remember" value="1"> <?php esc_html_e('Manter conectado', 'sciflow-wp'); ?></label>
            <a href="<?php echo esc_url(wp_lostpassword_url()); ?>"><?php esc_html_e('Esqueci minha senha', 'sciflow-wp'); ?></a>
        </div>
        <button type="submit" class="sf-btn sf-btn--primary sf-btn--block"><?php esc_html_e('Entrar', 'sciflow-wp'); ?></button>
    </form>

    <?php if ($sf_can_register) : ?>
        <form class="sf-form sf-account__panel" data-panel="register" data-sf-ajax="sciflow_register" data-sf-nonce="account" <?php echo 'register' === $sf_tab ? '' : 'hidden'; ?>>
            <input type="hidden" name="redirect_to" value="<?php echo esc_attr($sf_redirect); ?>">
            <input type="hidden" name="locale" value="<?php echo esc_attr(determine_locale()); ?>">
            <div class="sf-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
            <p class="sf-help"><?php esc_html_e('Crie sua conta para submeter resumos. A submissão não exige inscrição prévia no congresso.', 'sciflow-wp'); ?></p>
            <?php if (SciFlow_Account_Approval::enabled()) : ?>
                <p class="sf-callout"><?php esc_html_e('O envio de resumos é exclusivo para associados ativos. Depois do cadastro, a organização confirma sua associação e libera o envio; você recebe um e-mail.', 'sciflow-wp'); ?></p>
            <?php endif; ?>
            <div class="sf-field">
                <label class="sf-label" for="sf-reg-name"><?php esc_html_e('Nome completo', 'sciflow-wp'); ?> <span class="sf-req">*</span></label>
                <input type="text" id="sf-reg-name" name="name" class="sf-input" autocomplete="name" required>
            </div>
            <div class="sf-field">
                <label class="sf-label" for="sf-reg-email"><?php esc_html_e('E-mail', 'sciflow-wp'); ?> <span class="sf-req">*</span></label>
                <input type="email" id="sf-reg-email" name="email" class="sf-input" autocomplete="email" required>
                <p class="sf-help"><?php esc_html_e('Toda a comunicação sobre os trabalhos será enviada para este e-mail.', 'sciflow-wp'); ?></p>
            </div>
            <div class="sf-grid sf-grid--2">
                <div class="sf-field">
                    <label class="sf-label" for="sf-reg-inst"><?php esc_html_e('Instituição', 'sciflow-wp'); ?> <span class="sf-req">*</span></label>
                    <input type="text" id="sf-reg-inst" name="institution" class="sf-input" autocomplete="organization" required>
                </div>
                <div class="sf-field">
                    <label class="sf-label" for="sf-reg-country"><?php esc_html_e('País', 'sciflow-wp'); ?> <span class="sf-req">*</span></label>
                    <input type="text" id="sf-reg-country" name="country" class="sf-input" autocomplete="country-name" required>
                </div>
            </div>
            <div class="sf-field">
                <label class="sf-label" for="sf-reg-pass"><?php esc_html_e('Senha (mínimo 8 caracteres)', 'sciflow-wp'); ?> <span class="sf-req">*</span></label>
                <input type="password" id="sf-reg-pass" name="password" class="sf-input" autocomplete="new-password" minlength="8" required>
            </div>
            <div class="sf-consent">
                <label><input type="checkbox" name="privacy" value="1" required>
                    <span><?php
                    if ($sf_privacy_url) {
                        echo wp_kses_post(sprintf(
                            /* translators: %s: privacy policy URL */
                            __('Li e aceito a <a href="%s" target="_blank" rel="noopener">política de privacidade</a>.', 'sciflow-wp'),
                            esc_url($sf_privacy_url)
                        ));
                    } else {
                        esc_html_e('Autorizo o uso dos meus dados para a organização do congresso.', 'sciflow-wp');
                    }
                    ?></span></label>
            </div>
            <button type="submit" class="sf-btn sf-btn--primary sf-btn--block"><?php esc_html_e('Criar conta', 'sciflow-wp'); ?></button>
        </form>
    <?php endif; ?>
</div>
