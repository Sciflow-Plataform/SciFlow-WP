<?php
/**
 * Email template: account notices (pending, approved, rejected, new account to approve).
 *
 * @var string $site_name
 * @var string $headline
 * @var string $message
 * @var string $reason
 * @var string $link
 * @var string $btn_text
 * @var string $details   Optional HTML (already escaped).
 */
if (!defined('ABSPATH'))
    exit;
$brand = SciFlow_Branding::email();
?>
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;font-family:<?php echo esc_attr($brand['font']); ?>;background:#f4f7fa;">
    <div style="max-width:600px;margin:30px auto;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,0.08);">
        <?php if ($brand['logo_url']) : ?>
            <div style="background:#ffffff;padding:18px 30px;text-align:center;border-bottom:1px solid #eeeeee;"><img src="<?php echo esc_url($brand['logo_url']); ?>" alt="<?php echo esc_attr($site_name); ?>" style="display:inline-block;max-height:64px;max-width:260px;"></div>
        <?php endif; ?>
        <div style="background:<?php echo esc_attr($brand['primary']); ?>;padding:26px 30px;text-align:center;">
            <h1 style="color:<?php echo esc_attr($brand['contrast']); ?>;margin:0;font-size:21px;"><?php echo esc_html($headline); ?></h1>
        </div>
        <div style="padding:30px;color:#333;font-size:15px;line-height:1.6;">
            <p style="margin:0 0 16px;"><?php echo wp_kses_post($message); ?></p>
            <?php if (!empty($details)) : ?>
                <div style="background:#f7f7f9;border-radius:8px;padding:14px 18px;margin:0 0 16px;font-size:14px;"><?php echo wp_kses_post($details); ?></div>
            <?php endif; ?>
            <?php if (!empty($reason)) : ?>
                <div style="background:#fff8e1;border-left:4px solid #f0ad4e;border-radius:4px;padding:14px 18px;margin:0 0 16px;font-size:14px;"><?php echo nl2br(esc_html($reason)); ?></div>
            <?php endif; ?>
            <?php if (!empty($link)) : ?>
                <div style="text-align:center;margin:26px 0 6px;">
                    <a href="<?php echo esc_url($link); ?>" style="display:inline-block;padding:12px 28px;background:<?php echo esc_attr($brand['primary']); ?>;color:<?php echo esc_attr($brand['contrast']); ?>;text-decoration:none;border-radius:6px;font-weight:600;font-size:14px;"><?php echo esc_html($btn_text); ?></a>
                </div>
            <?php endif; ?>
            <p style="margin:24px 0 0;color:#999;font-size:12px;text-align:center;"><?php echo esc_html($site_name); ?></p>
        </div>
    </div>
</body>
</html>
