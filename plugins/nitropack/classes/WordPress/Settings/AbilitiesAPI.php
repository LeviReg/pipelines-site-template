<?php

namespace NitroPack\WordPress\Settings;
use NitroPack\WordPress\NitroPack;

/**
 * Abilities API settings for NitroPack
 */
class AbilitiesAPI {
    /** @var string */
    public $option_name;
    public function __construct() {
        add_action( 'wp_ajax_nitropack_set_abilities_api', [ $this, 'nitropack_set_abilities_api_ajax' ] );
        $this->option_name = 'nitropack-abilitiesAPI';
    }

    /**
     * AJAX handler when toggling the setting in the Dashboard
     * @return void
     */
    public function nitropack_set_abilities_api_ajax() {
        nitropack_verify_ajax_nonce( $_REQUEST );
        $option = (int) ! empty( $_POST["abilitiesApiStatus"] );
        // update_option() returns false when the value did not change: that is not a failure.
        $updated = update_option( $this->option_name, $option ) || (int) get_option( $this->option_name ) === $option;
        if ( $updated ) {
            NitroPack::getInstance()->getLogger()->notice( 'Abilities API is ' . ( $option === 1 ? 'enabled' : 'disabled' ) );
            nitropack_json_and_exit( [ "type" => "success", "message" => nitropack_admin_toast_msgs( 'success' ), 'abilitiesAPIStatus' => $option ] );
        } else {
            NitroPack::getInstance()->getLogger()->error( 'Abilities API cannot be ' . ( $option === 1 ? 'enabled' : 'disabled' ) );
            nitropack_json_and_exit( [
                "type" => "error",
                "message" => nitropack_admin_toast_msgs( 'error' )
            ] );
        }
    }
    /**
     * Renders the Abilities API option in the Dashboard
     * @return void
     */
    public function render() {
        $abilitiesAPIStatus = (int) get_option( $this->option_name, 0 );
        ?>
        <div class="nitro-option" id="abilities-api-widget">
            <div class="nitro-option-main">
                <div class="text-box">
                    <h6><?php esc_html_e( 'AI Agent Access', 'nitropack' ); ?></h6>
                    <p><?php esc_html_e( 'Allow AI agents to read and manage NitroPack settings on this site.', 'nitropack' ); ?>
                        <a href="https://support.nitropack.io/en/articles/18173144-nitropack-abilities" target="_blank">
                            <?php esc_html_e( 'Learn more', 'nitropack' ); ?>
                        </a>
                    </p>

                </div>
                <?php $components = new Components();
                $components->render_toggle( 'abilitiesApiStatus', $abilitiesAPIStatus ); ?>
            </div>
        </div>
        <?php
    }
}