<?php
// Removes the plugin's settings when it's deleted from the Plugins screen.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
delete_option('getsendr_settings');
delete_option('getsendr_status');
