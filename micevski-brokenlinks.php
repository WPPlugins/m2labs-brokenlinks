<?php
/**
 * Plugin Name: M2Labs BrokenLinks
 * Plugin URI: https://ranklens.si/
 * Description: Branded internal broken-link scanner for WordPress and Multisite with reports, redirect detection, suggestions and controlled replacements.
 * Version: 1.4.2
 * Author: M2Labs
 * Author URI: https://ranklens.si
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: m2labs-brokenlinks
 * Network: true
 */
if (!defined('ABSPATH')) exit;

define('M2LABS_BROKENLINKS_VERSION','1.4.2');
define('M2LABS_BROKENLINKS_FILE',__FILE__);
define('M2LABS_BROKENLINKS_DIR',plugin_dir_path(__FILE__));
define('M2LABS_BROKENLINKS_URL',plugin_dir_url(__FILE__));
require_once M2LABS_BROKENLINKS_DIR.'includes/class-m2labs-brokenlinks.php';
register_activation_hook(__FILE__, ['M2Labs_BrokenLinks_Plugin','activate']);
add_action('plugins_loaded', ['M2Labs_BrokenLinks_Plugin','instance']);
