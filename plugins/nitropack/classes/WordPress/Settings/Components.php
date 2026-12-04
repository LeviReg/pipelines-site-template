<?php

namespace NitroPack\WordPress\Settings;
/**
 * Class Components
 *
 * This class handles the settings components for the NitroPack plugin in WordPress.
 *
 * @package NitroPack\WordPress\Settings
 */
class Components {

	/**
	 * @var string $plugin_dir_url The URL of the plugin directory.
	 */
	private $plugin_dir_url;
	/**
	 * @var string $img_path The URL path to the plugin's image assets.
	 */
	private $img_path;
	/**
	 * Components constructor.
	 *
	 * Initializes the plugin directory URL.
	 */
	public function __construct() {
		$this->plugin_dir_url = plugin_dir_url( NITROPACK_FILE );
		$this->img_path = $this->plugin_dir_url . 'assets/img/';
	}
	/**
	 * Get the URL of the notification icon based on the type.
	 *
	 * @param string $type The type of notification (success, danger, warning, info).
	 * @return string The URL of the notification icon.
	 */
	private function get_icon_notification_url( string $type ) {
		$icon_path = $this->img_path;
		switch ( $type ) {
			case 'success':
				return $icon_path . 'check.svg';
			case 'error':
				return $icon_path . 'alert-triangle.svg';
			case 'warning':
				return $icon_path . 'info.svg';
			case 'info':
				return $icon_path . 'bell.svg';
			default:
				return $icon_path . 'bell.svg';
		}
	}
	/**
	 * Get the HTML for the notification icon based on the type.
	 *
	 * @param string $type The type of notification (success, danger, warning, info).
	 * @return string The HTML string for the notification icon.
	 */
	private function get_icon_notification( string $type ) {
		$icon_path = $this->get_icon_notification_url( $type );
		return '<img src="' . $icon_path . '" class="icon" width="16" height="16" alt="icon-' . $type . '">';
	}

	/**
	 * Renders a notification message.
	 *
	 * @param string $msg The notification message to display.
	 * @param string $type The type of notification (e.g., 'info', 'warning, 'error', 'success' and 'promo'. Defaults to 'info'.
	 * @param bool|string $title The title of the notification. If false, the notification is displayed without a title.
	 * @param bool|string $actions The actions of the notification, mostly buttons (CTAs).
	 * @param bool|array $classes The css classes of the notification. If present, an array must be used.
	 * @param bool|string $dismissibleId The ID used for dismissing the notification as cookie in np_notices.js
	 * @param bool|string $dismissBy by option or transient.
	 * @param bool|array $app_notification An array containing 'end_date' and 'id' for app-specific notifications. If false, no app-specific notification is rendered.
	 *
	 * @return void
	 */
	public function render_notification( string $msg, $type = false, $title = false, $actions = false, $classes = false, $dismissibleId = false, $dismissBy = false, $app_notification = false ) {
		$default_classes = [ 'nitro-notification', 'notification-' . $type ];

		if ( ! $title ) {
			$default_classes[] = 'compact';
		}
		if ( $app_notification ) {
			$default_classes[] = 'app-notification';
		}

		if ( ! $type ) {
			$type = 'info';
		}

		if ( $dismissibleId ) {

			$classes[] = 'is-dismissible';

			if ( $dismissBy === 'option' ) {
				$classes[] = 'dismiss-by-option';
				$notices = get_option( 'nitropack-dismissed-notices' );
				/* Don't display if dismissed by option */
				if ( $notices && is_array( $notices ) && in_array( $dismissibleId, $notices ) ) {
					return;
				}
			}
			if ( $dismissBy === 'transient' ) {
				$classes[] = 'dismiss-by-transient';
				$notice = get_transient( $dismissibleId );
				/* Don't display if dismissed by transient and the time has passed  */
				if ( $notice && time() < $notice ) {
					return;
				}
			}

		}

		if ( $classes && is_array( $classes ) ) {
			$default_classes = array_merge( $default_classes, $classes );
		}
		$default_classes = implode( ' ', $default_classes );

		echo '<div class="' . $default_classes . '">';
		?>
		<div class="notification-inner">
			<div class="title-msg">
				<div class="title-wrapper">
					<?php if ( $title ) {
						echo $this->get_icon_notification( $type );
						echo '<h5 class="title">' . $title . '</h5>';
					} ?>
				</div>
				<div class="msg">
					<?php if ( ! $title ) {
						echo $this->get_icon_notification( $type );
					}
					echo $msg;
					?>
				</div>
			</div>
			<div class="col-span-4 actions">
				<?php
				if ( $actions ) {
					echo $actions;
				}
				if ( isset( $app_notification['cta_details_list'] ) && is_array( $app_notification['cta_details_list'] ) ) {
					foreach ( $app_notification['cta_details_list'] as $cta ) {
						echo '<a href="' . esc_url( $cta['url'] ) . '" class="btn btn-' . esc_attr( $app_notification['type'] ) . '" target="_blank">' . esc_html( $cta['text'] ) . '</a>';
					}
				}
				if ( $app_notification && $app_notification['end_date'] && $app_notification['id'] ) {
					$dismiss_url = $app_notification['dismiss_url'] ? $app_notification['dismiss_url'] : '';
					echo '<a class="btn btn-secondary btn-dismiss" data-notification_end="' . $app_notification['end_date'] . '" data-notification_id="' . $app_notification['id'] . '" data-dismiss-url="' . $dismiss_url . '">' . esc_html__( 'Dismiss', 'nitropack' ) . '</a>';
				} else if ( $dismissibleId && $dismissBy === 'option' ) {
					echo '<a class="btn btn-secondary btn-dismiss" data-dismissible-id="' . $dismissibleId . '">' . esc_html__( 'Dismiss', 'nitropack' ) . '</a>';
				}

				?>
			</div>
		</div>
		</div>
	<?php }
	/**
	 * Renders a toggle switch.
	 *
	 * @param string $id The ID attribute for the checkbox input.
	 * @param int|bool|string|null $value The value to determine if the checkbox should be checked. If the value is greater than 0, the checkbox will be checked.
	 *                                    Deliberately not typed as ?int: get_option() returns strings, and an empty string or false
	 *                                    (e.g. an option saved as false) would otherwise throw a TypeError and white-screen the dashboard.
	 */
	public function render_toggle( string $id, $value, array $attr = [] ) {
		$disabled = ! empty( $attr['disabled'] ) ? 'disabled' : '';
		?>
		<label class="inline-flex items-center cursor-pointer ml-auto">
			<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $id ); ?>" <?php echo $disabled; ?> class="sr-only peer" <?php echo (int) $value > 0 ? "checked" : ""; ?>>
			<div class="toggle"></div>
		</label>
		<?php
	}
	/**
	 * Renders a button or link element with specified attributes and options.
	 *
	 * @param array $args {
	 *     Array of arguments for rendering the button or link.
	 *
	 *     @type string $text       The text to display inside the button or link. Default empty.
	 *     @type string $type       The type of element to render, either 'button' or 'link'. Default 'button'.
	 *     @type string $classes    CSS classes to apply to the element. Default 'btn btn-secondary'.
	 *     @type string|null $href  The URL for the link element. Only used if 'type' is 'link'. Default null.
	 *     @type string $icon       The filename of the icon to display inside the element. Default empty.
	 *     @type array $attributes  Additional HTML attributes to apply to the element. Default empty array.
	 * }
	 * @return void
	 */
	public function render_button( $args ) {
		$defaults = [
			'text' => '',
			'type' => 'button',
			'classes' => 'btn btn-secondary',
			'href' => null,
			'icon' => '',
			'attributes' => []
		];
		$options = wp_parse_args( $args, $defaults );
		$attrs = '';
		foreach ( $options['attributes'] as $key => $value ) {
			$attrs .= sprintf( ' %s="%s"', esc_attr( $key ), esc_attr( $value ) );
		}
		if ( $options['type'] === 'button' ) : ?>
			<button <?php else :
			echo '<a href="' . $options['href'] . '"'; ?> 		<?php endif; ?>
			class="<?php echo esc_attr( $options['classes'] ); ?>" <?php echo $attrs; ?>>
			<?php if ( $options['icon'] ) : ?>
				<img src="<?php echo esc_url( $this->img_path . $options['icon'] ); ?>" class="inline-block mr-2" alt="">
			<?php endif; ?>
			<span class="btn-text"><?php echo esc_html( $options['text'], 'nitropack' ); ?></span>
			<?php if ( $options['type'] === 'button' ) : ?>
			</button>
		<?php else : ?>
			</a>
		<?php endif; ?>
	<?php
	}
	/**
	 * Renders a tooltip with the specified text and icon.
	 *
	 * @param string $id The unique identifier for the tooltip.
	 * @param string $text The text content to display inside the tooltip.
	 * @param string $icon The filename of the icon to display (default is 'info.svg').
	 */
	public function render_tooltip( $id, $text, $icon = 'info.svg' ) { ?>
		<span class="tooltip-icon" data-tooltip-target="tooltip-<?php echo $id; ?>">
			<img src="<?php echo $this->img_path . $icon; ?>" alt="info">
		</span>
		<div id="tooltip-<?php echo $id; ?>" role="tooltip" class="tooltip-container hidden">
			<?php echo wp_kses_post( $text ); ?>
			<div class="tooltip-arrow" data-popper-arrow></div>
		</div>
		<?php
	}
	/**
	 * Renders a fancy radio button component.
	 *
	 * @param string $value   The value attribute for the radio button.
	 * @param string $id      The id attribute for the radio button.
	 * @param string $name    The name attribute for the radio button.
	 * @param bool   $checked Whether the radio button is checked.
	 * @param string $label   The label text for the radio button.
	 * @param string|false $text    Additional text to display under the label.
	 */
	public function render_fancy_radio( $value, $id, $name, $checked, $label, $text ) { ?>
		<div class="fancy-radio-container <?php echo $checked ? "selected" : ""; ?>" data-value="<?php echo $value; ?>">
			<div class="fancy-radio <?php echo $checked ? "selected" : ""; ?>"><span class="input-fancy-radio"></span></div>
			<label for="<?php echo $id; ?>"><?php echo $label; ?>
				<?php
				if ( $text ) : ?>
					<p><?php echo $text; ?></p>
				<?php endif; ?>
			</label>
		</div>
		<?php
	}
}
