<?php
add_action( 'wp_enqueue_scripts', 'bikini_bottom_enqueue_styles' );

function bikini_bottom_enqueue_styles() {
    wp_enqueue_style(
        'bikini-bottom-style',
        get_stylesheet_uri(),
        array(),
        wp_get_theme()->get( 'Version' )
    );
}