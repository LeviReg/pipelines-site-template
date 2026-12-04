<?php
/*
Plugin Name: AJAX Post Search and Filter
Plugin URI:  https://wordpress.org/plugins/ajax-post-search-and-filter/
Description: Lightning-fast AJAX post filtering. Checkbox, radio & select filters, date range, sort, exclude/include, RTL support and more. No page reload.
Version: 2.3
Author: niravkaneriya
Author URI: https://github.com/NiravKaneriya
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: ajax-post-filter
Requires at least: 5.6
Requires PHP: 7.4
Tested up to: 7.1
*/

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'APF_VERSION', '2.3' );
define( 'APF_DIR',     plugin_dir_path( __FILE__ ) );
define( 'APF_URL',     plugin_dir_url( __FILE__ ) );

require_once APF_DIR . 'admin/admin-settings.php';

class APF_Post_Filter {

    public function __construct() {
        add_shortcode( 'ajaxpose_post_filter',              [ $this, 'render_shortcode' ] );
        add_action( 'wp_enqueue_scripts',                   [ $this, 'enqueue_scripts' ] );
        add_action( 'wp_ajax_ajaxpose_filter_posts',        [ $this, 'filter_posts' ] );
        add_action( 'wp_ajax_nopriv_ajaxpose_filter_posts', [ $this, 'filter_posts' ] );
    }

    public function enqueue_scripts() {
        wp_enqueue_style(  'apf-style',  APF_URL . 'assets/style.css',  [], APF_VERSION );
        wp_enqueue_script( 'apf-script', APF_URL . 'assets/script.js', ['jquery'], APF_VERSION, true );
        wp_localize_script( 'apf-script', 'apf_data', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'apf_filter_nonce' ),
        ] );
        $this->inject_css_vars();
    }

    private function inject_css_vars() {
        $s = wp_parse_args( get_option( 'apf_settings', [] ), apf_default_settings() );
        $shadow = $s['card_shadow'] === 'yes' ? '0 4px 16px rgba(0,0,0,0.10)' : 'none';
        $css = ":root{
--apf-card-bg:{$s['card_bg']};--apf-card-border:{$s['card_border']};
--apf-card-radius:{$s['card_radius']}px;--apf-card-border-width:{$s['card_border_width']}px;
--apf-card-shadow:{$shadow};--apf-title-color:{$s['title_color']};
--apf-title-size:{$s['title_size']}px;--apf-title-weight:{$s['title_weight']};
--apf-excerpt-color:{$s['excerpt_color']};--apf-excerpt-size:{$s['excerpt_size']}px;
--apf-readmore-color:{$s['readmore_color']};--apf-btn-bg:{$s['btn_bg']};
--apf-btn-color:{$s['btn_color']};--apf-btn-radius:{$s['btn_radius']}px;
--apf-img-height:{$s['img_height']}px;--apf-accent:{$s['accent_color']};
--apf-sidebar-bg:{$s['sidebar_bg']};--apf-meta-color:{$s['meta_color']};
--apf-meta-size:{$s['meta_size']}px;}";
        if ( ! empty( $s['custom_css'] ) ) $css .= $s['custom_css'];
        wp_add_inline_style( 'apf-style', $css );
    }

    private function get_template_path( $file ) {
        $theme = get_stylesheet_directory() . '/ajaxpose/' . $file;
        if ( file_exists( $theme ) ) return $theme;
        $parent = get_template_directory() . '/ajaxpose/' . $file;
        if ( file_exists( $parent ) ) return $parent;
        return APF_DIR . 'templates/' . $file;
    }

    public function render_shortcode( $atts ) {
        $atts = shortcode_atts( [
            'post'               => 'post',
            'taxonomy'           => 'category',
            'cols'               => '3',
            'per_page'           => '6',
            'load_type'          => 'button',
            'logic'              => 'separate',
            'filter_type'        => 'checkbox',
            'taxonomy_config'    => '',
            'show_author_filter' => '0',
            'show_date_filter'   => '0',
            'show_sort'          => '1',
            'collapsible'        => '0',
            'show_thumbnail'     => '1',
            'thumb_size'         => 'medium',
            'fallback_image'     => '',
            'show_author_meta'   => '0',
            'show_date_meta'     => '0',
            'date_format'        => 'd-m-Y',
            'search_placeholder' => 'Search...',
            'rtl'                => '0',
            'exclude'            => '',
            'include'            => '',
            'exclude_category'   => '',
            'include_category'   => '',
            'exclude_categories' => '',
            'include_categories' => '',
            'exclude_cat'        => '',
            'include_cat'        => '',
        ], $atts );

        $post_types  = array_filter( array_map( 'sanitize_key', explode( ',', $atts['post'] ) ) );
        $taxonomies  = array_filter( array_map( 'sanitize_key', explode( ',', $atts['taxonomy'] ) ) );
        $cols        = in_array( intval($atts['cols']), [1,2,3] ) ? intval($atts['cols']) : 3;
        $per_page    = max( 1, intval($atts['per_page']) );
        $load_type   = in_array( $atts['load_type'], ['button','scroll'] ) ? $atts['load_type'] : 'button';
        $logic       = in_array( $atts['logic'], ['separate','common'] ) ? $atts['logic'] : 'separate';
        $filter_type = in_array( $atts['filter_type'], ['checkbox','radio','select'] ) ? $atts['filter_type'] : 'checkbox';
        $collapsible = $atts['collapsible'] === '1';
        $show_sort   = $atts['show_sort'] !== '0';
        $show_thumb  = $atts['show_thumbnail'] !== '0';
        $show_author_filter = $atts['show_author_filter'] === '1';
        $show_date_filter   = $atts['show_date_filter']   === '1';
        $show_author_meta   = $atts['show_author_meta']   === '1';
        $show_date_meta     = $atts['show_date_meta']     === '1';
        $date_format  = sanitize_text_field( $atts['date_format'] );
        $fallback_img = esc_url( $atts['fallback_image'] );
        $placeholder  = esc_attr( $atts['search_placeholder'] );
        $rtl          = $atts['rtl'] === '1';
        $exclude_ids  = array_filter( array_map( 'intval', explode(',', $atts['exclude']) ) );
        $include_ids  = array_filter( array_map( 'intval', explode(',', $atts['include']) ) );
        $exclude_cat_val = !empty($atts['exclude_category']) ? $atts['exclude_category'] : (!empty($atts['exclude_categories']) ? $atts['exclude_categories'] : $atts['exclude_cat']);
        $include_cat_val = !empty($atts['include_category']) ? $atts['include_category'] : (!empty($atts['include_categories']) ? $atts['include_categories'] : $atts['include_cat']);
        $exclude_cat_ids = array_filter( array_map( 'intval', explode(',', $exclude_cat_val) ) );
        $include_cat_ids = array_filter( array_map( 'intval', explode(',', $include_cat_val) ) );
        $thumb_size   = sanitize_text_field( $atts['thumb_size'] );

        $taxonomy_config = [];
        if ( ! empty($atts['taxonomy_config']) ) {
            $decoded = json_decode( html_entity_decode($atts['taxonomy_config']), true );
            if ( is_array($decoded) ) {
                foreach ( $decoded as $k => $v ) {
                    if ( in_array($v,['checkbox','radio','select']) ) $taxonomy_config[sanitize_key($k)] = $v;
                }
            }
        }

        $all_terms = [];
        foreach ( $taxonomies as $tax ) {
            $term_args = ['taxonomy'=>$tax,'hide_empty'=>false];
            if (!empty($exclude_cat_ids)) {
                $term_args['exclude'] = $exclude_cat_ids;
            }
            if (!empty($include_cat_ids)) {
                $term_args['include'] = $include_cat_ids;
            }
            $terms = get_terms($term_args);
            if ( !is_wp_error($terms) && !empty($terms) ) $all_terms[$tax] = $terms;
        }

        $authors = [];
        if ( $show_author_filter ) {
            $authors = get_users(['who'=>'authors','has_published_posts'=>$post_types,'orderby'=>'display_name','order'=>'ASC']);
        }

        $wrapper_class = 'apf-wrapper' . ($rtl ? ' apf-rtl' : '');

        ob_start(); ?>
        <div class="<?php echo esc_attr($wrapper_class); ?>"
             data-post-types="<?php echo esc_attr(json_encode($post_types)); ?>"
             data-logic="<?php echo esc_attr($logic); ?>"
             data-per-page="<?php echo esc_attr($per_page); ?>"
             data-load-type="<?php echo esc_attr($load_type); ?>"
             data-cols="<?php echo esc_attr($cols); ?>"
             data-show-thumbnail="<?php echo $show_thumb?'1':'0'; ?>"
             data-thumb-size="<?php echo esc_attr($thumb_size); ?>"
             data-fallback-image="<?php echo esc_attr($fallback_img); ?>"
             data-show-author-meta="<?php echo $show_author_meta?'1':'0'; ?>"
             data-show-date-meta="<?php echo $show_date_meta?'1':'0'; ?>"
             data-date-format="<?php echo esc_attr($date_format); ?>"
             data-exclude="<?php echo esc_attr(implode(',',$exclude_ids)); ?>"
             data-include="<?php echo esc_attr(implode(',',$include_ids)); ?>"
             data-exclude-category="<?php echo esc_attr(implode(',',$exclude_cat_ids)); ?>"
             data-include-category="<?php echo esc_attr(implode(',',$include_cat_ids)); ?>">
        <div class="apf-layout">
        <aside class="apf-sidebar">
            <div class="apf-search-wrap">
                <input type="text" class="apf-search" placeholder="<?php echo $placeholder; ?>">
                <span class="apf-search-icon">&#128269;</span>
            </div>
            <div class="apf-filters">

            <?php /* Author filter */ ?>
            <?php if ( $show_author_filter && !empty($authors) ) :
                $a_type = $taxonomy_config['_author'] ?? $filter_type; ?>
            <div class="apf-filter-group<?php echo $collapsible?' apf-collapsible':''; ?>">
                <div class="apf-filter-label<?php echo $collapsible?' apf-toggle-label':''; ?>"><?php esc_html_e('Author','ajax-post-filter'); ?><?php if($collapsible): ?><span class="apf-toggle-icon">&#8964;</span><?php endif; ?></div>
                <div class="apf-filter-items">
                <?php if ($a_type==='select'): ?>
                    <select class="apf-select-filter apf-author-filter apf-author-select">
                        <option value=""><?php esc_html_e('All Authors','ajax-post-filter'); ?></option>
                        <?php foreach($authors as $au): ?><option value="<?php echo esc_attr($au->ID); ?>"><?php echo esc_html($au->display_name); ?></option><?php endforeach; ?>
                    </select>
                <?php elseif($a_type==='radio'): ?>
                    <label class="apf-check-label"><input type="radio" class="apf-author-filter" name="apf_author_group" value="" checked><span class="apf-radio-custom"></span><?php esc_html_e('All Authors','ajax-post-filter'); ?></label>
                    <?php foreach($authors as $au): ?>
                    <label class="apf-check-label"><input type="radio" class="apf-author-filter" name="apf_author_group" value="<?php echo esc_attr($au->ID); ?>"><span class="apf-radio-custom"></span><?php echo esc_html($au->display_name); ?></label>
                    <?php endforeach; ?>
                <?php else: ?>
                    <?php foreach($authors as $au): ?>
                    <label class="apf-check-label"><input type="checkbox" class="apf-author-filter" value="<?php echo esc_attr($au->ID); ?>"><span class="apf-checkbox-custom"></span><?php echo esc_html($au->display_name); ?></label>
                    <?php endforeach; ?>
                <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php foreach($all_terms as $taxonomy=>$terms):
                $tax_obj   = get_taxonomy($taxonomy);
                $tax_label = $tax_obj?$tax_obj->label:ucfirst($taxonomy);
                $tax_type  = $taxonomy_config[$taxonomy]??$filter_type;
                $r_name    = 'apf_tax_'.$taxonomy.'_group'; ?>
            <div class="apf-filter-group<?php echo $collapsible?' apf-collapsible':''; ?>">
                <div class="apf-filter-label<?php echo $collapsible?' apf-toggle-label':''; ?>"><?php echo esc_html($tax_label); ?><?php if($collapsible): ?><span class="apf-toggle-icon">&#8964;</span><?php endif; ?></div>
                <div class="apf-filter-items">
                <?php if($tax_type==='select'): ?>
                    <select class="apf-select-filter apf-category-filter" data-taxonomy="<?php echo esc_attr($taxonomy); ?>">
                        <option value=""><?php printf(esc_html__('All %s','ajax-post-filter'),esc_html($tax_label)); ?></option>
                        <?php foreach($terms as $term): ?><option value="<?php echo esc_attr($term->slug); ?>" data-label="<?php echo esc_attr($term->name); ?>"><?php echo esc_html($term->name); ?></option><?php endforeach; ?>
                    </select>
                <?php elseif($tax_type==='radio'): ?>
                    <label class="apf-check-label"><input type="radio" class="apf-category-filter" data-taxonomy="<?php echo esc_attr($taxonomy); ?>" name="<?php echo esc_attr($r_name); ?>" value="" checked><span class="apf-radio-custom"></span><?php esc_html_e('All','ajax-post-filter'); ?></label>
                    <?php $max=6; foreach($terms as $i=>$term): if($i===$max) echo '<div class="apf-extra-terms" style="display:none;">'; ?>
                    <label class="apf-check-label"><input type="radio" class="apf-category-filter" data-taxonomy="<?php echo esc_attr($taxonomy); ?>" data-label="<?php echo esc_attr($term->name); ?>" name="<?php echo esc_attr($r_name); ?>" value="<?php echo esc_attr($term->slug); ?>"><span class="apf-radio-custom"></span><?php echo esc_html($term->name); ?></label>
                    <?php endforeach; if(count($terms)>$max) echo '</div><span class="apf-show-more">+ '.esc_html__('Show More','ajax-post-filter').'</span>'; ?>
                <?php else: ?>
                    <?php $max=6; foreach($terms as $i=>$term): if($i===$max) echo '<div class="apf-extra-terms" style="display:none;">'; ?>
                    <label class="apf-check-label"><input type="checkbox" class="apf-category-filter" data-taxonomy="<?php echo esc_attr($taxonomy); ?>" data-label="<?php echo esc_attr($term->name); ?>" value="<?php echo esc_attr($term->slug); ?>"><span class="apf-checkbox-custom"></span><?php echo esc_html($term->name); ?></label>
                    <?php endforeach; if(count($terms)>$max) echo '</div><span class="apf-show-more">+ '.esc_html__('Show More','ajax-post-filter').'</span>'; ?>
                <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>

            <?php if($show_date_filter): ?>
            <div class="apf-filter-group<?php echo $collapsible?' apf-collapsible':''; ?>">
                <div class="apf-filter-label<?php echo $collapsible?' apf-toggle-label':''; ?>"><?php esc_html_e('Date Range','ajax-post-filter'); ?><?php if($collapsible): ?><span class="apf-toggle-icon">&#8964;</span><?php endif; ?></div>
                <div class="apf-filter-items apf-date-range">
                    <div class="apf-date-presets">
                        <?php foreach(['today'=>'Today','yesterday'=>'Yesterday','last7'=>'Last 7 days','last30'=>'Last 30 days','thismonth'=>'This Month','lastmonth'=>'Last Month','thisyear'=>'This Year','lastyear'=>'Last Year'] as $k=>$v): ?>
                        <button type="button" class="apf-date-preset" data-preset="<?php echo $k; ?>"><?php echo esc_html($v); ?></button>
                        <?php endforeach; ?>
                    </div>
                    <div class="apf-date-custom">
                        <label class="apf-date-label"><?php esc_html_e('From','ajax-post-filter'); ?></label>
                        <input type="date" class="apf-date-from apf-date-input">
                        <label class="apf-date-label"><?php esc_html_e('To','ajax-post-filter'); ?></label>
                        <input type="date" class="apf-date-to apf-date-input">
                    </div>
                    <button type="button" class="apf-clear-date">&#10005; <?php esc_html_e('Clear dates','ajax-post-filter'); ?></button>
                </div>
            </div>
            <?php endif; ?>

            </div>
            <button type="button" class="apf-reset-btn">&#10005; <?php esc_html_e('Reset All Filters','ajax-post-filter'); ?></button>
        </aside>

        <div class="apf-main">
            <div class="apf-top-bar">
                <div class="apf-results-count"></div>
                <?php if($show_sort): ?>
                <div class="apf-sort-wrap">
                    <span class="apf-sort-label"><?php esc_html_e('Sort by','ajax-post-filter'); ?> |</span>
                    <select class="apf-sort-select">
                        <option value="date_desc"><?php esc_html_e('Newest','ajax-post-filter'); ?></option>
                        <option value="date_asc"><?php esc_html_e('Oldest','ajax-post-filter'); ?></option>
                        <option value="title_asc"><?php esc_html_e('Title A–Z','ajax-post-filter'); ?></option>
                        <option value="title_desc"><?php esc_html_e('Title Z–A','ajax-post-filter'); ?></option>
                    </select>
                </div>
                <?php endif; ?>
            </div>
            <div class="apf-active-chips"></div>
            <div class="apf-posts-wrap">
                <div class="apf-posts apf-cols-<?php echo esc_attr($cols); ?>"></div>
            </div>
            <?php if($load_type==='button'): ?>
            <div class="apf-load-more-wrap">
                <button type="button" class="apf-load-more"><?php esc_html_e('Load More','ajax-post-filter'); ?></button>
            </div>
            <?php endif; ?>
        </div>
        </div></div>
        <?php
        return ob_get_clean();
    }

    public function filter_posts() {
        if ( !isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])),'apf_filter_nonce') ) {
            wp_send_json_error(['message'=>'Invalid nonce.']);
        }

        $post_types = isset($_POST['post_types'])?array_map('sanitize_key',wp_unslash((array)$_POST['post_types'])):['post'];
        $selected_terms = [];
        if (isset($_POST['selected_terms'])&&is_array($_POST['selected_terms'])) {
            foreach(wp_unslash($_POST['selected_terms']) as $tax=>$terms) {
                $tax=sanitize_key($tax);
                if(is_array($terms)) $selected_terms[$tax]=array_map('sanitize_title',$terms);
            }
        }
        $author_ids=[];
        if(isset($_POST['author_ids'])&&is_array($_POST['author_ids'])) $author_ids=array_filter(array_map('absint',wp_unslash($_POST['author_ids'])));
        $date_after  = sanitize_text_field(wp_unslash($_POST['date_after']  ??''));
        $date_before = sanitize_text_field(wp_unslash($_POST['date_before'] ??''));
        $allowed_sorts=['date_desc','date_asc','title_asc','title_desc'];
        $sort=sanitize_text_field(wp_unslash($_POST['sort']??'date_desc'));
        if(!in_array($sort,$allowed_sorts,true)) $sort='date_desc';
        $orderby_map=['date_desc'=>['orderby'=>'date','order'=>'DESC'],'date_asc'=>['orderby'=>'date','order'=>'ASC'],'title_asc'=>['orderby'=>'title','order'=>'ASC'],'title_desc'=>['orderby'=>'title','order'=>'DESC']];
        $sort_args=$orderby_map[$sort];
        $logic    = sanitize_text_field(wp_unslash($_POST['logic']   ??'separate'));
        $paged    = max(1,intval(wp_unslash($_POST['paged']   ??1)));
        $per_page = max(1,intval(wp_unslash($_POST['per_page']??6)));
        $search   = sanitize_text_field(wp_unslash($_POST['search']  ??''));
        $thumb_size       = sanitize_text_field(wp_unslash($_POST['thumb_size']      ??'medium'));
        $show_thumbnail   = sanitize_text_field(wp_unslash($_POST['show_thumbnail']  ??'1'));
        $show_author_meta = sanitize_text_field(wp_unslash($_POST['show_author_meta']??'0'));
        $show_date_meta   = sanitize_text_field(wp_unslash($_POST['show_date_meta']  ??'0'));
        $date_format      = sanitize_text_field(wp_unslash($_POST['date_format']     ??'d-m-Y'));
        $fallback         = esc_url_raw(wp_unslash($_POST['fallback_image']??''));
        $exclude_ids=array_filter(array_map('intval',explode(',',wp_unslash($_POST['exclude']??''))));
        $include_ids=array_filter(array_map('intval',explode(',',wp_unslash($_POST['include']??''))));
        $exclude_cat_ids=array_filter(array_map('intval',explode(',',wp_unslash($_POST['exclude_category']??''))));
        $include_cat_ids=array_filter(array_map('intval',explode(',',wp_unslash($_POST['include_category']??''))));

        $args=['post_type'=>$post_types,'posts_per_page'=>$per_page,'paged'=>$paged,'post_status'=>'publish','s'=>$search,'orderby'=>$sort_args['orderby'],'order'=>$sort_args['order']];
        if(!empty($exclude_ids)) $args['post__not_in']=$exclude_ids;
        if(!empty($include_ids)) $args['post__in']=$include_ids;
        if(!empty($author_ids))  $args['author__in']=$author_ids;
        if($date_after||$date_before){$args['date_query']=['inclusive'=>true];if($date_after)$args['date_query']['after']=$date_after;if($date_before)$args['date_query']['before']=$date_before;}

        $tq=[];
        if(!empty($selected_terms)){
            foreach($selected_terms as $t=>$s_arr){
                if(!empty($s_arr)) $tq[]=['taxonomy'=>sanitize_key($t),'field'=>'slug','terms'=>array_map('sanitize_title',(array)$s_arr),'operator'=>'IN'];
            }
            if($logic==='common'&&count($tq)>1) $tq['relation']='AND';
        }

        $fixed_tq=[];
        if(!empty($exclude_cat_ids)){
            $ex_terms = get_terms(['include'=>$exclude_cat_ids,'hide_empty'=>false]);
            $grouped_ex = [];
            if(!is_wp_error($ex_terms)&&!empty($ex_terms)){
                foreach($ex_terms as $et){ $grouped_ex[$et->taxonomy][]=$et->term_id; }
            }
            if(empty($grouped_ex)) $grouped_ex['category']=$exclude_cat_ids;
            foreach($grouped_ex as $ex_tax=>$ex_ids){
                $fixed_tq[]=['taxonomy'=>sanitize_key($ex_tax),'field'=>'term_id','terms'=>$ex_ids,'operator'=>'NOT IN','include_children'=>true];
            }
        }
        if(!empty($include_cat_ids)){
            $in_terms = get_terms(['include'=>$include_cat_ids,'hide_empty'=>false]);
            $grouped_in = [];
            if(!is_wp_error($in_terms)&&!empty($in_terms)){
                foreach($in_terms as $it){ $grouped_in[$it->taxonomy][]=$it->term_id; }
            }
            if(empty($grouped_in)) $grouped_in['category']=$include_cat_ids;
            foreach($grouped_in as $in_tax=>$in_ids){
                $fixed_tq[]=['taxonomy'=>sanitize_key($in_tax),'field'=>'term_id','terms'=>$in_ids,'operator'=>'IN','include_children'=>true];
            }
        }

        if(!empty($fixed_tq)){
            if(!empty($tq)){
                $combined_tq=['relation'=>'AND',$tq];
                foreach($fixed_tq as $ft){ $combined_tq[]=$ft; }
                $args['tax_query']=$combined_tq;
            } else {
                if(count($fixed_tq)>1) $fixed_tq['relation']='AND';
                $args['tax_query']=$fixed_tq;
            }
        } elseif(!empty($tq)){
            $args['tax_query']=$tq;
        }

        $query=new WP_Query($args);

        global $wpdb;
        $sql_where=$wpdb->prepare('WHERE p.post_type IN ('.implode(',',array_fill(0,count($post_types),'%s')).') AND p.post_status=%s',...array_merge($post_types,['publish']));
        $sql_join='';
        if(!empty($author_ids)){$ph=implode(',',array_fill(0,count($author_ids),'%d'));$sql_where.=$wpdb->prepare(" AND p.post_author IN ($ph)",...$author_ids);}
        if(!empty($exclude_ids)){$ph=implode(',',array_fill(0,count($exclude_ids),'%d'));$sql_where.=$wpdb->prepare(" AND p.ID NOT IN ($ph)",...$exclude_ids);}
        if(!empty($include_ids)){$ph=implode(',',array_fill(0,count($include_ids),'%d'));$sql_where.=$wpdb->prepare(" AND p.ID IN ($ph)",...$include_ids);}
        if(!empty($exclude_cat_ids)){$ph=implode(',',array_fill(0,count($exclude_cat_ids),'%d'));$sql_where.=$wpdb->prepare(" AND p.ID NOT IN (SELECT tr_ex.object_id FROM {$wpdb->term_relationships} AS tr_ex INNER JOIN {$wpdb->term_taxonomy} AS tt_ex ON tr_ex.term_taxonomy_id=tt_ex.term_taxonomy_id WHERE tt_ex.term_id IN ($ph))",...$exclude_cat_ids);}
        if(!empty($include_cat_ids)){$ph=implode(',',array_fill(0,count($include_cat_ids),'%d'));$sql_where.=$wpdb->prepare(" AND p.ID IN (SELECT tr_in.object_id FROM {$wpdb->term_relationships} AS tr_in INNER JOIN {$wpdb->term_taxonomy} AS tt_in ON tr_in.term_taxonomy_id=tt_in.term_taxonomy_id WHERE tt_in.term_id IN ($ph))",...$include_cat_ids);}
        if($date_after)  $sql_where.=$wpdb->prepare(' AND p.post_date>=%s',$date_after.' 00:00:00');
        if($date_before) $sql_where.=$wpdb->prepare(' AND p.post_date<=%s',$date_before.' 23:59:59');
        $tidx=0;
        foreach($selected_terms as $taxonomy=>$slugs){
            if(empty($slugs)) continue; $tidx++;
            $ph=implode(',',array_fill(0,count($slugs),'%s'));
            $sql_join.=$wpdb->prepare(" INNER JOIN {$wpdb->term_relationships} AS tr{$tidx} ON(p.ID=tr{$tidx}.object_id) INNER JOIN {$wpdb->term_taxonomy} AS tt{$tidx} ON(tr{$tidx}.term_taxonomy_id=tt{$tidx}.term_taxonomy_id AND tt{$tidx}.taxonomy=%s) INNER JOIN {$wpdb->terms} AS t{$tidx} ON(tt{$tidx}.term_id=t{$tidx}.term_id AND t{$tidx}.slug IN($ph))",$taxonomy,...$slugs);
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $total_filtered=(int)$wpdb->get_var("SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} AS p {$sql_join} {$sql_where}");
        if($total_filtered<(int)$query->found_posts) $total_filtered=(int)$query->found_posts;

        $template=$this->get_template_path('loop-post.php');
        global $apf_display;
        $apf_display=['show_thumbnail'=>$show_thumbnail,'thumb_size'=>$thumb_size,'fallback_image'=>$fallback,'show_author_meta'=>$show_author_meta,'show_date_meta'=>$show_date_meta,'date_format'=>$date_format,'is_first_post'=>true];

        ob_start();
        if($query->have_posts()){$i=0;while($query->have_posts()){$query->the_post();$apf_display['is_first_post']=($paged===1&&$i===0);include $template;$i++;}wp_reset_postdata();}
        else echo '<p class="apf-no-posts">'.esc_html__('No posts found.','ajax-post-filter').'</p>';
        $html=ob_get_clean();

        wp_send_json(['html'=>$html,'found_posts'=>(int)$query->found_posts,'total_filtered'=>(int)$total_filtered,'max_pages'=>(int)$query->max_num_pages,'current_page'=>(int)$paged]);
    }
}
new APF_Post_Filter();
