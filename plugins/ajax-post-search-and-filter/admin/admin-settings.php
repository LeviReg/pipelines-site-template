<?php
if(!defined('ABSPATH')) exit;
function apf_default_settings(){return['card_bg'=>'#fffef0','card_border'=>'#e2c97e','card_border_width'=>'1','card_radius'=>'12','card_shadow'=>'yes','title_color'=>'#1a202c','title_size'=>'17','title_weight'=>'bold','excerpt_color'=>'#718096','excerpt_size'=>'14','readmore_color'=>'#3b82f6','btn_bg'=>'#3b82f6','btn_color'=>'#ffffff','btn_radius'=>'6','img_height'=>'200','accent_color'=>'#3b82f6','sidebar_bg'=>'#f8fafc','meta_color'=>'#94a3b8','meta_size'=>'12','custom_css'=>''];}
function apf_color_field($name,$value){$colors=['#ffffff','#f8fafc','#1e293b','#000000','#fef2f2','#ef4444','#b91c1c','#fff7ed','#fb923c','#fefce8','#facc15','#ca8a04','#f0fdf4','#4ade80','#16a34a','#eff6ff','#60a5fa','#3b82f6','#1d4ed8','#eef2ff','#818cf8','#6366f1','#fdf4ff','#c084fc','#a855f7','#7e22ce','#fdf2f8','#f472b6','#ec4899','#fffef0','#e2c97e','#94a3b8','#64748b','#374151','#f1f5f9','#e2e8f0','#cbd5e0','#0f172a','#312e81','#1e1b4b','#f59e0b','#d97706','#22c55e','#15803d','#7c3aed','#dc2626'];echo '<div class="apf-color-wrap"><span class="apf-swatch" style="background:'.esc_attr($value).'" data-target="'.esc_attr($name).'"></span><input type="text" name="'.esc_attr($name).'" value="'.esc_attr($value).'" class="apf-color-hex" maxlength="7"><div class="apf-picker-popup"><div class="apf-picker-palette">';foreach($colors as $c) echo '<span class="apf-picker-swatch" style="background:'.esc_attr($c).'" data-color="'.esc_attr($c).'"></span>';echo '</div><div class="apf-picker-hex-row"><input type="text" class="apf-picker-hex-input" value="'.esc_attr($value).'" maxlength="7"><button type="button" class="apf-picker-apply">Apply</button></div></div></div>';}
function apf_number($n,$v,$min=0,$max=100){echo '<input type="number" name="'.esc_attr($n).'" value="'.esc_attr($v).'" min="'.esc_attr($min).'" max="'.esc_attr($max).'" class="ajaxpose-number">';}
function apf_select($n,$v,$opts){echo '<select name="'.esc_attr($n).'" class="ajaxpose-select">';foreach($opts as $k=>$l) echo '<option value="'.esc_attr($k).'"'.selected($v,$k,false).'>'.esc_html($l).'</option>';echo '</select>';}
function apf_get_post_types_list(){$types=get_post_types(['public'=>true],'objects');$l=[];foreach($types as $t) $l[]=['name'=>$t->name,'label'=>$t->label];return $l;}
function apf_get_taxonomies_list(){$taxes=get_taxonomies(['public'=>true],'objects');$l=[];foreach($taxes as $t) $l[]=['name'=>$t->name,'label'=>$t->label];return $l;}
function apf_get_all_posts_data(){
    $apf_all_posts = get_posts(['post_type'=>'any','posts_per_page'=>-1,'post_status'=>'publish','fields'=>'ids']);
    $apf_posts_data = [];
    if (!empty($apf_all_posts)) {
        foreach($apf_all_posts as $pid){
            $title = get_the_title($pid);
            $apf_posts_data[] = ['id'=>$pid,'title'=>!empty($title)?$title:'(no title)'];
        }
    }
    return $apf_posts_data;
}

function apf_get_all_categories_data(){
    $apf_cats_data = [];
    $tax_objs = get_taxonomies(['public'=>true], 'objects');
    if (!empty($tax_objs)) {
        foreach ($tax_objs as $t_name => $t_obj) {
            if (in_array($t_name, ['nav_menu', 'link_category', 'post_format'], true)) continue;
            $terms = get_terms([
                'taxonomy'   => $t_name,
                'hide_empty' => false,
            ]);
            if (!is_wp_error($terms) && !empty($terms)) {
                foreach ($terms as $t) {
                    $t_label = !empty($t_obj->labels->singular_name) ? $t_obj->labels->singular_name : (!empty($t_obj->label) ? $t_obj->label : $t_name);
                    $apf_cats_data[] = [
                        'id'        => $t->term_id,
                        'title'     => $t->name,
                        'slug'      => $t->slug,
                        'taxonomy'  => $t->taxonomy,
                        'tax_label' => $t_label
                    ];
                }
            }
        }
    }
    if (empty($apf_cats_data)) {
        $cats = get_categories(['hide_empty'=>false]);
        if (!is_wp_error($cats) && !empty($cats)) {
            foreach ($cats as $c) {
                $apf_cats_data[] = [
                    'id'        => $c->term_id,
                    'title'     => $c->name,
                    'slug'      => $c->slug,
                    'taxonomy'  => 'category',
                    'tax_label' => 'Category'
                ];
            }
        }
    }
    return $apf_cats_data;
}

add_action('admin_menu',function(){add_menu_page(__('Post Filter','ajax-post-filter'),__('Post Filter','ajax-post-filter'),'manage_options','apf-settings','apf_render_settings_page','dashicons-filter',58);add_submenu_page('apf-settings',__('Style Settings','ajax-post-filter'),__('Style Settings','ajax-post-filter'),'manage_options','apf-settings','apf_render_settings_page');add_submenu_page('apf-settings',__('Shortcode Generator','ajax-post-filter'),__('Shortcode Generator','ajax-post-filter'),'manage_options','apf-generator','apf_render_generator_page');});
add_action('admin_init',function(){register_setting('apf_settings_group','apf_settings','apf_sanitize_settings');});
add_action('admin_enqueue_scripts',function($hook){
    if(strpos($hook,'apf')===false) return;
    wp_enqueue_style('apf-admin',APF_URL.'assets/admin.css',[],APF_VERSION);
    wp_enqueue_script('apf-admin-js',APF_URL.'assets/admin.js',['jquery'],APF_VERSION,true);
    wp_localize_script('apf-admin-js','apf_posts_list',apf_get_all_posts_data());
    wp_localize_script('apf-admin-js','apf_categories_list',apf_get_all_categories_data());
});
function apf_sanitize_settings($in){$d=apf_default_settings();$c=[];$hex=['card_bg','card_border','title_color','excerpt_color','readmore_color','btn_bg','btn_color','accent_color','sidebar_bg','meta_color'];$ints=['card_border_width','card_radius','title_size','excerpt_size','btn_radius','img_height','meta_size'];foreach($hex as $f){$c[$f]=isset($in[$f])&&preg_match('/^#[0-9a-fA-F]{3,6}$/',trim($in[$f]))?sanitize_hex_color(trim($in[$f])):$d[$f];}foreach($ints as $f){$c[$f]=isset($in[$f])?absint($in[$f]):$d[$f];}$c['card_shadow']=isset($in['card_shadow'])&&$in['card_shadow']==='yes'?'yes':'no';$c['title_weight']=in_array($in['title_weight']??'',['bold','600','700','normal'])?$in['title_weight']:'bold';$c['custom_css']=isset($in['custom_css'])?wp_strip_all_tags($in['custom_css']):'';return $c;}

function apf_render_settings_page(){
$s=wp_parse_args(get_option('apf_settings',[]),apf_default_settings());
if(isset($_GET['settings-updated'])) echo '<div class="notice notice-success is-dismissible"><p>'.esc_html__('Settings saved.','ajax-post-filter').'</p></div>';
?><div class="wrap ajaxpose-admin">
<h1><?php esc_html_e('Post Filter — Style Settings','ajax-post-filter');?></h1>
<p class="ajaxpose-subtitle"><?php esc_html_e('Customize how your filter widget looks.','ajax-post-filter');?></p>
<form method="post" action="options.php"><?php settings_fields('apf_settings_group');?>
<div class="ajaxpose-settings-grid">
<div class="ajaxpose-card"><div class="ajaxpose-card-header"><?php esc_html_e('Card Style','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<div class="ajaxpose-row"><label><?php esc_html_e('Background','ajax-post-filter');?></label><?php apf_color_field('apf_settings[card_bg]',$s['card_bg']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Border Color','ajax-post-filter');?></label><?php apf_color_field('apf_settings[card_border]',$s['card_border']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Border Width','ajax-post-filter');?> <span class="ajaxpose-unit">px</span></label><?php apf_number('apf_settings[card_border_width]',$s['card_border_width'],0,10);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Border Radius','ajax-post-filter');?> <span class="ajaxpose-unit">px</span></label><?php apf_number('apf_settings[card_radius]',$s['card_radius'],0,40);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Box Shadow','ajax-post-filter');?></label><?php apf_select('apf_settings[card_shadow]',$s['card_shadow'],['yes'=>'Yes','no'=>'No']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Image Height','ajax-post-filter');?> <span class="ajaxpose-unit">px</span></label><?php apf_number('apf_settings[img_height]',$s['img_height'],80,600);?></div>
</div></div>
<div class="ajaxpose-card"><div class="ajaxpose-card-header"><?php esc_html_e('Typography','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<div class="ajaxpose-row"><label><?php esc_html_e('Title Color','ajax-post-filter');?></label><?php apf_color_field('apf_settings[title_color]',$s['title_color']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Title Size','ajax-post-filter');?> <span class="ajaxpose-unit">px</span></label><?php apf_number('apf_settings[title_size]',$s['title_size'],12,40);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Title Weight','ajax-post-filter');?></label><?php apf_select('apf_settings[title_weight]',$s['title_weight'],['bold'=>'Bold','600'=>'600','700'=>'700','normal'=>'Normal']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Excerpt Color','ajax-post-filter');?></label><?php apf_color_field('apf_settings[excerpt_color]',$s['excerpt_color']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Excerpt Size','ajax-post-filter');?> <span class="ajaxpose-unit">px</span></label><?php apf_number('apf_settings[excerpt_size]',$s['excerpt_size'],11,24);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Read More Color','ajax-post-filter');?></label><?php apf_color_field('apf_settings[readmore_color]',$s['readmore_color']);?></div>
</div></div>
<div class="ajaxpose-card"><div class="ajaxpose-card-header"><?php esc_html_e('Buttons & Accent','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<div class="ajaxpose-row"><label><?php esc_html_e('Load More BG','ajax-post-filter');?></label><?php apf_color_field('apf_settings[btn_bg]',$s['btn_bg']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Load More Text','ajax-post-filter');?></label><?php apf_color_field('apf_settings[btn_color]',$s['btn_color']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Button Radius','ajax-post-filter');?> <span class="ajaxpose-unit">px</span></label><?php apf_number('apf_settings[btn_radius]',$s['btn_radius'],0,40);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Accent Color','ajax-post-filter');?></label><?php apf_color_field('apf_settings[accent_color]',$s['accent_color']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Sidebar BG','ajax-post-filter');?></label><?php apf_color_field('apf_settings[sidebar_bg]',$s['sidebar_bg']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Meta Color','ajax-post-filter');?></label><?php apf_color_field('apf_settings[meta_color]',$s['meta_color']);?></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Meta Size','ajax-post-filter');?> <span class="ajaxpose-unit">px</span></label><?php apf_number('apf_settings[meta_size]',$s['meta_size'],10,20);?></div>
</div></div>
<div class="ajaxpose-card ajaxpose-card-full"><div class="ajaxpose-card-header"><?php esc_html_e('Custom CSS','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<textarea name="apf_settings[custom_css]" rows="8" class="ajaxpose-css-editor"><?php echo esc_textarea($s['custom_css']);?></textarea>
<p class="ajaxpose-css-hint"><?php esc_html_e('Use selectors:','ajax-post-filter');?> <code>.apf-wrapper</code> <code>.apf-post</code> <code>.apf-post-title</code> <code>.apf-post-excerpt</code> <code>.apf-read-more</code> <code>.apf-load-more</code> <code>.apf-sidebar</code></p>
</div></div>
</div>
<div class="ajaxpose-save-bar"><?php submit_button(__('Save Settings','ajax-post-filter'),'primary','submit',false,['class'=>'button button-primary ajaxpose-save-btn']);?><span class="ajaxpose-save-note"><?php esc_html_e('Changes apply to all filter widgets on your site.','ajax-post-filter');?></span></div>
</form></div><?php
}

function apf_render_generator_page(){?>
<div class="wrap ajaxpose-admin">
<h1><?php esc_html_e('Shortcode Generator','ajax-post-filter');?></h1>
<p class="ajaxpose-subtitle"><?php esc_html_e('Configure your filter widget and copy the shortcode.','ajax-post-filter');?></p>
<div class="ajaxpose-generator-wrap">
<div class="ajaxpose-gen-controls">

<div class="ajaxpose-card"><div class="ajaxpose-card-header">&#128269; <?php esc_html_e('Filter Type','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<div class="ajaxpose-row"><label><?php esc_html_e('Global Filter Type','ajax-post-filter');?></label><select id="gen-filter-type" class="ajaxpose-select"><option value="checkbox"><?php esc_html_e('☑ Checkbox (multi-select)','ajax-post-filter');?></option><option value="radio"><?php esc_html_e('◉ Radio (single-select)','ajax-post-filter');?></option><option value="select"><?php esc_html_e('▾ Select (dropdown)','ajax-post-filter');?></option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Author Filter','ajax-post-filter');?></label><select id="gen-author-filter" class="ajaxpose-select"><option value="0">No</option><option value="1">Yes</option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Date Filter','ajax-post-filter');?></label><select id="gen-date-filter" class="ajaxpose-select"><option value="0">No</option><option value="1">Yes</option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Collapsible','ajax-post-filter');?></label><select id="gen-collapsible" class="ajaxpose-select"><option value="0">No</option><option value="1">Yes</option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Sort Bar','ajax-post-filter');?></label><select id="gen-show-sort" class="ajaxpose-select"><option value="1">Yes</option><option value="0">No</option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('RTL Layout','ajax-post-filter');?></label><select id="gen-rtl" class="ajaxpose-select"><option value="0">No</option><option value="1">Yes</option></select></div>
</div></div>

<div class="ajaxpose-card"><div class="ajaxpose-card-header">&#128197; <?php esc_html_e('Post Meta on Card','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<div class="ajaxpose-row"><label><?php esc_html_e('Show Author','ajax-post-filter');?></label><select id="gen-show-author-meta" class="ajaxpose-select"><option value="0">No</option><option value="1">Yes</option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Show Date','ajax-post-filter');?></label><select id="gen-show-date-meta" class="ajaxpose-select"><option value="0">No</option><option value="1">Yes</option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Date Format','ajax-post-filter');?></label><select id="gen-date-format" class="ajaxpose-select"><option value="d-m-Y">DD-MM-YYYY</option><option value="m-d-Y">MM-DD-YYYY</option><option value="Y-m-d">YYYY-MM-DD</option><option value="F j, Y">Month D, YYYY</option><option value="M j, Y">Mon D, YYYY</option><option value="j M Y">D Mon YYYY</option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Fallback Image','ajax-post-filter');?></label><input type="text" id="gen-fallback-image" placeholder="https://..." class="ajaxpose-text-input"></div>
</div></div>

<div class="ajaxpose-card"><div class="ajaxpose-card-header">&#128204; <?php esc_html_e('Post Types','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<div class="ajaxpose-multi-select" id="gen-post-types">
<?php foreach(apf_get_post_types_list() as $pt):?><label class="ajaxpose-multi-option"><input type="checkbox" value="<?php echo esc_attr($pt['name']);?>" <?php echo $pt['name']==='post'?'checked':'';?>><?php echo esc_html($pt['label']);?> <small>(<?php echo esc_html($pt['name']);?>)</small></label><?php endforeach;?>
</div></div></div>

<div class="ajaxpose-card"><div class="ajaxpose-card-header">&#127991; <?php esc_html_e('Taxonomies','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<div class="ajaxpose-multi-select" id="gen-taxonomies">
<?php foreach(apf_get_taxonomies_list() as $tax):?><label class="ajaxpose-multi-option"><input type="checkbox" value="<?php echo esc_attr($tax['name']);?>" data-label="<?php echo esc_attr($tax['label']);?>" <?php echo $tax['name']==='category'?'checked':'';?>><?php echo esc_html($tax['label']);?> <small>(<?php echo esc_html($tax['name']);?>)</small></label><?php endforeach;?>
</div></div></div>

<div class="ajaxpose-card" id="gen-tax-config-card" style="display:none"><div class="ajaxpose-card-header">&#9881;&#65039; <?php esc_html_e('Per-Taxonomy Filter Type','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<p class="ajaxpose-hint"><?php esc_html_e('Override per taxonomy. Leave unchanged to use global type.','ajax-post-filter');?></p>
<div id="gen-tax-config-rows"></div>
</div></div>

<div class="ajaxpose-card"><div class="ajaxpose-card-header">&#128444;&#65039; <?php esc_html_e('Layout & Display','ajax-post-filter');?></div><div class="ajaxpose-card-body">
<div class="ajaxpose-row"><label><?php esc_html_e('Columns','ajax-post-filter');?></label>
<div class="ajaxpose-col-picker">
<button type="button" class="ajaxpose-col-btn" data-cols="1"><svg viewBox="0 0 20 28"><rect x="1" y="1" width="18" height="26" rx="2"/></svg> 1</button>
<button type="button" class="ajaxpose-col-btn" data-cols="2"><svg viewBox="0 0 40 28"><rect x="1" y="1" width="17" height="26" rx="2"/><rect x="22" y="1" width="17" height="26" rx="2"/></svg> 2</button>
<button type="button" class="ajaxpose-col-btn active" data-cols="3"><svg viewBox="0 0 52 28"><rect x="1" y="1" width="14" height="26" rx="2"/><rect x="19" y="1" width="14" height="26" rx="2"/><rect x="37" y="1" width="14" height="26" rx="2"/></svg> 3</button>
</div></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Posts Per Page','ajax-post-filter');?></label><input type="number" id="gen-per-page" value="6" min="1" max="100" class="ajaxpose-number"></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Load Type','ajax-post-filter');?></label><select id="gen-load-type" class="ajaxpose-select"><option value="button"><?php esc_html_e('Load More Button','ajax-post-filter');?></option><option value="scroll"><?php esc_html_e('Infinite Scroll','ajax-post-filter');?></option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Filter Logic','ajax-post-filter');?></label><select id="gen-logic" class="ajaxpose-select"><option value="separate"><?php esc_html_e('Separate (OR)','ajax-post-filter');?></option><option value="common"><?php esc_html_e('Common (AND)','ajax-post-filter');?></option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Show Thumbnail','ajax-post-filter');?></label><select id="gen-show-thumb" class="ajaxpose-select"><option value="1">Yes</option><option value="0">No</option></select></div>
<div class="ajaxpose-row"><label><?php esc_html_e('Search Placeholder','ajax-post-filter');?></label><input type="text" id="gen-placeholder" value="Search..." class="ajaxpose-text-input"></div>
</div></div>

<div class="ajaxpose-card"><div class="ajaxpose-card-header">&#128683; <?php esc_html_e('Exclude / Include Posts','ajax-post-filter');?></div><div class="ajaxpose-card-body">

<div class="ajaxpose-row ajaxpose-row-col">
<label><?php esc_html_e('Exclude Posts','ajax-post-filter');?></label>
<div class="apf-ms-wrap" id="gen-exclude-ms">
  <div class="apf-ms-chips" id="gen-exclude-chips"></div>
  <div class="apf-ms-input-row">
    <input type="text" class="apf-ms-search" placeholder="<?php esc_attr_e('Search post title or ID…','ajax-post-filter');?>" autocomplete="off">
  </div>
  <ul class="apf-ms-dropdown" style="display:none"></ul>
</div>
<input type="hidden" id="gen-exclude" value="">
</div>

<div class="ajaxpose-row ajaxpose-row-col">
<label><?php esc_html_e('Include Posts only','ajax-post-filter');?></label>
<div class="apf-ms-wrap" id="gen-include-ms">
  <div class="apf-ms-chips" id="gen-include-chips"></div>
  <div class="apf-ms-input-row">
    <input type="text" class="apf-ms-search" placeholder="<?php esc_attr_e('Search post title or ID…','ajax-post-filter');?>" autocomplete="off">
  </div>
  <ul class="apf-ms-dropdown" style="display:none"></ul>
</div>
<input type="hidden" id="gen-include" value="">
</div>

<p class="ajaxpose-hint"><?php esc_html_e('Search & select posts. Selected IDs will be used in the shortcode.','ajax-post-filter');?></p>
</div></div>

<div class="ajaxpose-card"><div class="ajaxpose-card-header">&#128194; <?php esc_html_e('Exclude / Include Categories','ajax-post-filter');?></div><div class="ajaxpose-card-body">

<div class="ajaxpose-row ajaxpose-row-col">
<label><?php esc_html_e('Exclude Categories','ajax-post-filter');?></label>
<div class="apf-ms-wrap" id="gen-exclude-cat-ms">
  <div class="apf-ms-chips" id="gen-exclude-cat-chips"></div>
  <div class="apf-ms-input-row">
    <input type="text" class="apf-ms-search" placeholder="<?php esc_attr_e('Search category name or ID…','ajax-post-filter');?>" autocomplete="off">
  </div>
  <ul class="apf-ms-dropdown" style="display:none"></ul>
</div>
<input type="hidden" id="gen-exclude-cat" value="">
</div>

<div class="ajaxpose-row ajaxpose-row-col">
<label><?php esc_html_e('Include Categories only','ajax-post-filter');?></label>
<div class="apf-ms-wrap" id="gen-include-cat-ms">
  <div class="apf-ms-chips" id="gen-include-cat-chips"></div>
  <div class="apf-ms-input-row">
    <input type="text" class="apf-ms-search" placeholder="<?php esc_attr_e('Search category name or ID…','ajax-post-filter');?>" autocomplete="off">
  </div>
  <ul class="apf-ms-dropdown" style="display:none"></ul>
</div>
<input type="hidden" id="gen-include-cat" value="">
</div>

<p class="ajaxpose-hint"><?php esc_html_e('Search & select categories. Selected IDs will be used in the shortcode.','ajax-post-filter');?></p>
</div></div>

<script>
window.apf_posts_list = <?php echo json_encode(apf_get_all_posts_data()); ?>;
window.apf_categories_list = <?php echo json_encode(apf_get_all_categories_data()); ?>;
</script>

</div>
<div class="ajaxpose-gen-output">
<div class="ajaxpose-shortcode-box">
<div class="ajaxpose-sc-header"><span>&#128203; <?php esc_html_e('Generated Shortcode','ajax-post-filter');?></span>
<div class="ajaxpose-sc-actions">
<span id="apf-save-indicator" style="display:none;font-size:11px;color:#22c55e;margin-right:8px;font-weight:600"></span>
<button class="ajaxpose-save-config-btn" id="apf-save-config">&#128190; <?php esc_html_e('Save','ajax-post-filter');?></button>
<button class="ajaxpose-copy-btn" id="apf-copy"><?php esc_html_e('Copy','ajax-post-filter');?></button>
</div></div>
<div class="ajaxpose-sc-code" id="apf-shortcode-output">[ajaxpose_post_filter]</div>
<div class="ajaxpose-sc-footer"><span class="ajaxpose-sc-note"><?php esc_html_e('Auto-saved as you configure.','ajax-post-filter');?></span><button class="ajaxpose-clear-btn" id="apf-clear-config">&#10005; <?php esc_html_e('Clear','ajax-post-filter');?></button></div>
</div>
<div class="ajaxpose-param-ref">
<div class="ajaxpose-sc-header">&#128218; <?php esc_html_e('Parameters','ajax-post-filter');?></div>
<table class="ajaxpose-ref-table"><thead><tr><th>Param</th><th>Default</th><th>Options</th></tr></thead><tbody>
<tr><td><code>post</code></td><td>post</td><td>post type(s)</td></tr>
<tr><td><code>taxonomy</code></td><td>category</td><td>taxonomy/ies</td></tr>
<tr><td><code>filter_type</code></td><td>checkbox</td><td>checkbox|radio|select</td></tr>
<tr><td><code>taxonomy_config</code></td><td>—</td><td>{"cat":"radio","tag":"select"}</td></tr>
<tr><td><code>cols</code></td><td>3</td><td>1|2|3</td></tr>
<tr><td><code>per_page</code></td><td>6</td><td>number</td></tr>
<tr><td><code>load_type</code></td><td>button</td><td>button|scroll</td></tr>
<tr><td><code>logic</code></td><td>separate</td><td>separate|common</td></tr>
<tr><td><code>show_author_filter</code></td><td>0</td><td>0|1</td></tr>
<tr><td><code>show_date_filter</code></td><td>0</td><td>0|1</td></tr>
<tr><td><code>show_sort</code></td><td>1</td><td>0|1</td></tr>
<tr><td><code>collapsible</code></td><td>0</td><td>0|1</td></tr>
<tr><td><code>show_thumbnail</code></td><td>1</td><td>0|1</td></tr>
<tr><td><code>fallback_image</code></td><td>—</td><td>URL</td></tr>
<tr><td><code>show_author_meta</code></td><td>0</td><td>0|1</td></tr>
<tr><td><code>show_date_meta</code></td><td>0</td><td>0|1</td></tr>
<tr><td><code>date_format</code></td><td>d-m-Y</td><td>PHP date string</td></tr>
<tr><td><code>rtl</code></td><td>0</td><td>0|1</td></tr>
<tr><td><code>exclude</code></td><td>—</td><td>5,10,23</td></tr>
<tr><td><code>include</code></td><td>—</td><td>1,2,3</td></tr>
<tr><td><code>exclude_category</code></td><td>—</td><td>3,8,12</td></tr>
<tr><td><code>include_category</code></td><td>—</td><td>1,4,7</td></tr>
</tbody></table>
</div></div>
</div></div><?php
}
