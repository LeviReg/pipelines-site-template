<?php
if ( ! defined('ABSPATH') ) exit;
global $apf_display;
$show_thumb  = ($apf_display['show_thumbnail']??'1')!=='0';
$thumb_size  = $apf_display['thumb_size']      ??'medium';
$fallback    = $apf_display['fallback_image']  ??'';
$show_author = ($apf_display['show_author_meta']??'0')==='1';
$show_date   = ($apf_display['show_date_meta']  ??'0')==='1';
$date_format = $apf_display['date_format']      ??'d-m-Y';
$has_thumb   = has_post_thumbnail();
$show_img    = $show_thumb && ($has_thumb || !empty($fallback));
?>
<div class="apf-post">
    <?php if ($show_img): ?>
    <div class="apf-post-thumbnail"><a href="<?php the_permalink(); ?>">
        <?php if($has_thumb): the_post_thumbnail($thumb_size);
        elseif(!empty($fallback)): ?><img src="<?php echo esc_url($fallback); ?>" alt="<?php the_title_attribute(); ?>" loading="lazy"><?php endif; ?>
    </a></div>
    <?php endif; ?>
    <div class="apf-post-body">
        <h2 class="apf-post-title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
        <div class="apf-post-excerpt"><?php
            if(has_excerpt()) the_excerpt();
            else echo '<p>'.esc_html(wp_trim_words(strip_shortcodes(get_the_content()),20,'...')).'</p>';
        ?></div>
        <?php if($show_author||$show_date): ?>
        <div class="apf-post-meta">
            <?php if($show_author): ?>
            <span class="apf-meta-author">
                <svg class="apf-meta-icon" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="5" r="3" stroke="currentColor" stroke-width="1.5"/><path d="M2 14c0-3.314 2.686-5 6-5s6 1.686 6 5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                <?php echo esc_html(get_the_author()); ?>
            </span>
            <?php endif; if($show_date): ?>
            <span class="apf-meta-date">
                <svg class="apf-meta-icon" viewBox="0 0 16 16" fill="none" aria-hidden="true"><rect x="1.5" y="3" width="13" height="11" rx="2" stroke="currentColor" stroke-width="1.5"/><path d="M5 1.5V4M11 1.5V4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><path d="M1.5 7h13" stroke="currentColor" stroke-width="1.5"/></svg>
                <?php echo esc_html(get_the_date($date_format)); ?>
            </span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <a class="apf-read-more" href="<?php the_permalink(); ?>"><?php esc_html_e('Learn More','ajax-post-filter'); ?></a>
    </div>
</div>
