<?php
if (!defined('ABSPATH')) exit;
?>
<div class="notice notice-info">
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('pmxi-telemetry'); ?>
        <input type="hidden" name="action" value="pmxi_telemetry" />
        <input type="hidden" name="source" value="notice" />
        <h3><?php esc_html_e('Help make WP All Import better', 'wp-all-import'); ?></h3>
        <p><?php esc_html_e('Share how you use WP All Import and WP All Export, and we\'ll know which features, add-ons and import types to improve first. You can change this anytime in Settings.', 'wp-all-import'); ?></p>
        <p>
            <button type="submit" class="button button-primary" name="allowed" value="1"><?php esc_html_e('Allow', 'wp-all-import'); ?></button>
            <button type="submit" class="button button-link" name="allowed" value="0"><?php esc_html_e('No thanks', 'wp-all-import'); ?></button>
        </p>
    </form>
</div>
