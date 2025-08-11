<?php
/**
 * Plugin Name:       Image to Text Converter
 * Plugin URI:        https://example.com/plugins/the-basics/
 * Description:       Converts uploaded images to text using Tesseract OCR.
 * Version:           1.0.0
 * Requires at least: 5.2
 * Requires PHP:      7.2
 * Author:            Your Name or Company
 * Author URI:        https://example.com/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       image-to-text-converter
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

// Activation, Deactivation, and Admin Notice Hooks
register_activation_hook(__FILE__, 'ittc_activate_plugin');
register_deactivation_hook(__FILE__, 'ittc_deactivate_plugin');
add_action('admin_notices', 'ittc_display_activation_notices');

/**
 * Plugin activation hook.
 * Checks for Tesseract OCR and sets a transient if not found.
 */
function ittc_activate_plugin() {
    // Attempt to execute tesseract --version
    // Using @ to suppress errors if the command doesn't exist or fails
    $tesseract_version_output = @shell_exec('tesseract --version 2>&1');

    // Check if Tesseract is available
    // A common success output starts with "tesseract"
    // A null return or empty string usually means command failed or not found
    if (empty($tesseract_version_output) || strpos(strtolower($tesseract_version_output), 'tesseract') === false) {
        // Tesseract not found or version command failed, set transient to show admin notice
        set_transient('ittc_admin_notice_tesseract_missing', true, 5 * 60); // Show for 5 minutes
    }
}

/**
 * Plugin deactivation hook.
 * Cleans up any transients set by the plugin.
 */
function ittc_deactivate_plugin() {
    delete_transient('ittc_admin_notice_tesseract_missing');
}

/**
 * Displays admin notices.
 * Specifically, shows a notice if Tesseract OCR was not detected during activation.
 */
function ittc_display_activation_notices() {
    if (get_transient('ittc_admin_notice_tesseract_missing')) {
        ?>
        <div class="notice notice-error is-dismissible">
            <p><?php _e( 'Image to Text Converter: Tesseract OCR does not appear to be installed or accessible on the server. The plugin may not function correctly. Please install Tesseract OCR and ensure it is in the system PATH and executable by the web server.', 'image-to-text-converter' ); ?></p>
        </div>
        <?php
        // Delete the transient so it doesn't show up repeatedly
        delete_transient('ittc_admin_notice_tesseract_missing');
    }
}

// Hook to add admin menu
add_action('admin_menu', 'ittc_add_admin_menu');

// Hook to enqueue admin styles
add_action('admin_enqueue_scripts', 'ittc_enqueue_admin_styles');

/**
 * Enqueues admin styles for the plugin page.
 *
 * @param string $hook_suffix The current admin page's hook suffix.
 */
function ittc_enqueue_admin_styles($hook_suffix) {
    // The menu_slug used in add_menu_page was 'image-to-text-converter'.
    // For a top-level page, the hook suffix is 'toplevel_page_YOUR_PLUGIN_SLUG'.
    $plugin_page_hook_suffix = 'toplevel_page_image-to-text-converter';

    if ($hook_suffix !== $plugin_page_hook_suffix) {
        return;
    }

    wp_enqueue_style(
        'ittc-admin-style', // Handle
        plugin_dir_url(__FILE__) . 'assets/ittc-admin-style.css', // Source
        array(), // Dependencies
        '1.0.0' // Version
    );
}


/**
 * Adds the plugin page to the admin menu.
 */
function ittc_add_admin_menu() {
    add_menu_page(
        __('Image to Text Converter', 'image-to-text-converter'), // Page title
        __('Image to Text', 'image-to-text-converter'),          // Menu title
        'manage_options',                                       // Capability
        'image-to-text-converter',                              // Menu slug
        'ittc_admin_page_html',                                 // Callback function
        'dashicons-media-document',                             // Icon URL
        100                                                     // Position
    );
}

/**
 * Renders the admin page HTML.
 */
function ittc_admin_page_html() {
    $upload_success_message = null; // For OCR success
    $upload_error_message = null;   // For upload or OCR errors
    $GLOBALS['ittc_extracted_text'] = null; // To store extracted text

    // Handle file upload
    if (isset($_POST['ittc_submit_image'])) {
        // Verify nonce
        if (isset($_POST['ittc_nonce']) && wp_verify_nonce($_POST['ittc_nonce'], 'ittc_image_upload_nonce')) {

            // Check if a file was selected
            if (isset($_FILES['ocr_image']) && $_FILES['ocr_image']['error'] === UPLOAD_ERR_NO_FILE) {
                $upload_error_message = __('Please select an image file to upload.', 'image-to-text-converter');
            }
            // Check if file was uploaded without other errors
            elseif (isset($_FILES['ocr_image']) && $_FILES['ocr_image']['error'] === UPLOAD_ERR_OK) {
                // WordPress environment setup
                if (!function_exists('wp_handle_upload')) {
                    require_once(ABSPATH . 'wp-admin/includes/file.php');
                }

                $uploaded_file = $_FILES['ocr_image'];
                $upload_overrides = array('test_form' => false);

                // Handle the upload
                $movefile = wp_handle_upload($uploaded_file, $upload_overrides);

                if ($movefile && !isset($movefile['error'])) {
                    $uploaded_file_path = $movefile['file'];

                    // Prepare and execute Tesseract command
                    $image_path_arg = escapeshellarg($uploaded_file_path);
                    // Basic command: tesseract image_path stdout
                    // To specify language: tesseract image_path stdout -l eng
                    // To specify multiple languages: tesseract image_path stdout -l eng+fra
                    $tesseract_command = "tesseract " . $image_path_arg . " stdout";

                    $extracted_text = shell_exec($tesseract_command);

                    if ($extracted_text !== null && !empty(trim($extracted_text))) {
                        $GLOBALS['ittc_extracted_text'] = $extracted_text;
                        $upload_success_message = __('Image uploaded and OCR processed successfully!', 'image-to-text-converter');
                        // Optionally, unlink the file if no longer needed:
                        // unlink($uploaded_file_path);
                    } elseif ($extracted_text === null) {
                        // shell_exec might return null if the command fails (e.g., tesseract not found)
                        $upload_error_message = __('Error executing Tesseract OCR. Please ensure Tesseract is installed, in the system PATH, and executable by the web server.', 'image-to-text-converter');
                        // Keep the uploaded file for debugging in this case
                    } else {
                        // Tesseract executed, but no text was found
                        $GLOBALS['ittc_extracted_text'] = ''; // Ensure it's an empty string for display
                        $upload_error_message = __('Image processed, but no text was found or extracted.', 'image-to-text-converter');
                        // Optionally, unlink the file if no longer needed:
                        // unlink($uploaded_file_path);
                    }
                } else {
                    $upload_error_message = sprintf(__('Error during file upload: %s', 'image-to-text-converter'), $movefile['error']);
                }
            } else {
                // Handle other file upload errors (e.g., file too large, partial upload, etc.)
                $php_file_upload_errors = array(
                    UPLOAD_ERR_OK         => __('There is no error, the file uploaded with success.', 'image-to-text-converter'),
                    UPLOAD_ERR_INI_SIZE   => __('The uploaded file exceeds the upload_max_filesize directive in php.ini.', 'image-to-text-converter'),
                    UPLOAD_ERR_FORM_SIZE  => __('The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form.', 'image-to-text-converter'),
                    UPLOAD_ERR_PARTIAL    => __('The uploaded file was only partially uploaded.', 'image-to-text-converter'),
                    UPLOAD_ERR_NO_FILE    => __('No file was uploaded.', 'image-to-text-converter'), // Should be caught above, but as a fallback
                    UPLOAD_ERR_NO_TMP_DIR => __('Missing a temporary folder.', 'image-to-text-converter'),
                    UPLOAD_ERR_CANT_WRITE => __('Failed to write file to disk.', 'image-to-text-converter'),
                    UPLOAD_ERR_EXTENSION  => __('A PHP extension stopped the file upload.', 'image-to-text-converter'),
                );
                $error_code = isset($_FILES['ocr_image']['error']) ? $_FILES['ocr_image']['error'] : UPLOAD_ERR_NO_FILE; // Default to NO_FILE if error code not set
                $upload_error_message = isset($php_file_upload_errors[$error_code]) ? $php_file_upload_errors[$error_code] : __('An unknown error occurred during file upload.', 'image-to-text-converter');

                // Avoid duplicating "No file was uploaded" if already handled by the specific UPLOAD_ERR_NO_FILE check
                if ($error_code !== UPLOAD_ERR_NO_FILE) {
                     $upload_error_message = sprintf(__('File upload error: %s', 'image-to-text-converter'), $upload_error_message);
                }

            }
        } else {
            // Nonce verification failed
            $upload_error_message = __('Security check failed. Please try again.', 'image-to-text-converter');
        }
    }

    ?>
    <div class="wrap ittc-admin-wrap">
        <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

        <div class="notice notice-warning is-dismissible">
            <p>
                <strong><?php _e('Important:', 'image-to-text-converter'); ?></strong>
                <?php _e('This plugin requires Tesseract OCR to be installed on the server.', 'image-to-text-converter'); ?>
                <?php _e('Please ensure that the <code>tesseract</code> command-line tool is available and executable by the web server.', 'image-to-text-converter'); ?>
                <?php _e('Contact your hosting provider or server administrator for assistance if Tesseract is not installed or if you are unsure.', 'image-to-text-converter'); ?>
            </p>
        </div>

        <?php
        <?php
        // Display success or error messages
        if ($upload_success_message) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($upload_success_message) . '</p></div>';
        }
        if ($upload_error_message) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($upload_error_message) . '</p></div>';
        }
        // The extracted text is displayed further down
        ?>

        <form method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('ittc_image_upload_nonce', 'ittc_nonce'); ?>

            <table class="form-table">
                <tr valign="top">
                    <th scope="row"><?php _e('Upload Image', 'image-to-text-converter'); ?></th>
                    <td><input type="file" name="ocr_image" id="ocr_image" /></td>
                </tr>
            </table>

            <?php submit_button(__('Upload and Convert', 'image-to-text-converter'), 'primary', 'ittc_submit_image'); ?>
        </form>

        <?php
        // Display extracted text
        if ( isset( $GLOBALS['ittc_extracted_text'] ) && ! empty( trim( $GLOBALS['ittc_extracted_text'] ) ) ) {
            ?>
            <h2><?php esc_html_e( 'Extracted Text:', 'image-to-text-converter' ); ?></h2>
            <textarea rows="15" cols="100" readonly class="widefat"><?php echo esc_textarea( $GLOBALS['ittc_extracted_text'] ); ?></textarea>
            <?php
        }
        // Note: If $GLOBALS['ittc_extracted_text'] is an empty string, it means OCR ran but found no text.
        // This case is already handled by $upload_error_message being set to
        // __('Image processed, but no text was found or extracted.', 'image-to-text-converter')
        // so, no specific "no text found" message is needed here again.
        ?>
    </div><!-- .ittc-admin-wrap -->
    <?php
}
