jQuery(function ($) {

    /* ── Color Picker ── */
    var $activePopup = null;
    $(document).on('click', '.apf-swatch', function (e) {
        e.stopPropagation();
        var $popup = $(this).siblings('.apf-picker-popup');
        var $hex   = $(this).siblings('.apf-color-hex');
        if ($activePopup && !$activePopup.is($popup)) $activePopup.hide();
        if ($popup.is(':visible')) { $popup.hide(); $activePopup = null; return; }
        var offset = $(this).offset();
        $popup.css({ top: offset.top + $(this).outerHeight() + 4, left: offset.left }).show();
        $popup.find('.apf-picker-hex-input').val($hex.val());
        $activePopup = $popup;
    });
    $(document).on('click', function () { if ($activePopup) { $activePopup.hide(); $activePopup = null; } });
    $(document).on('click', '.apf-picker-popup', function (e) { e.stopPropagation(); });
    $(document).on('click', '.apf-picker-swatch', function () {
        var color  = $(this).data('color');
        var $popup = $(this).closest('.apf-picker-popup');
        var $wrap  = $popup.closest('.apf-color-wrap');
        $wrap.find('.apf-swatch').css('background', color);
        $wrap.find('.apf-color-hex').val(color);
        $popup.find('.apf-picker-hex-input').val(color);
        $popup.hide(); $activePopup = null;
    });
    $(document).on('click', '.apf-picker-apply', function () {
        var $popup = $(this).closest('.apf-picker-popup');
        var color  = $popup.find('.apf-picker-hex-input').val().trim();
        if (!/^#[0-9a-fA-F]{3,6}$/.test(color)) return;
        var $wrap  = $popup.closest('.apf-color-wrap');
        $wrap.find('.apf-swatch').css('background', color);
        $wrap.find('.apf-color-hex').val(color);
        $popup.hide(); $activePopup = null;
    });
    $(document).on('input', '.apf-color-hex', function () {
        var val = $(this).val().trim();
        if (/^#[0-9a-fA-F]{3,6}$/.test(val)) $(this).siblings('.apf-swatch').css('background', val);
    });

    /* ── Column Picker ── */
    $(document).on('click', '.ajaxpose-col-btn', function () {
        $(this).closest('.ajaxpose-col-picker').find('.ajaxpose-col-btn').removeClass('active');
        $(this).addClass('active');
        generateShortcode();
    });

    /* ── Multi-select chips ── */
    $(document).on('click', '.ajaxpose-multi-option', function () {
        var $chk = $(this).find('input[type="checkbox"]');
        $chk.prop('checked', !$chk.prop('checked'));
        $(this).toggleClass('is-selected', $chk.prop('checked'));
        if ($(this).closest('#gen-taxonomies').length) rebuildTaxConfigRows();
        generateShortcode();
    });
    $('.ajaxpose-multi-option input:checked').closest('.ajaxpose-multi-option').addClass('is-selected');

    /* ── Per-taxonomy config rows ── */
    function getCurrentTaxTypes() {
        var c = {};
        $('.gen-tax-type').each(function () { c[$(this).data('tax')] = $(this).val(); });
        return c;
    }
    function rebuildTaxConfigRows() {
        var $card = $('#gen-tax-config-card'), $rows = $('#gen-tax-config-rows');
        var prev  = getCurrentTaxTypes();
        $rows.empty();
        var checked = [];
        $('#gen-taxonomies input:checked').each(function () {
            checked.push({ name: $(this).val(), label: $(this).data('label') || $(this).val() });
        });
        if (!checked.length) { $card.hide(); return; }
        $card.show();
        $.each(checked, function (i, tax) {
            var saved = prev[tax.name] || 'checkbox';
            $rows.append('<div class="ajaxpose-row"><label>' + $('<span>').text(tax.label).html() + '</label>' +
                '<select class="ajaxpose-select gen-tax-type" data-tax="' + $('<span>').text(tax.name).html() + '">' +
                '<option value="checkbox"' + (saved==='checkbox'?' selected':'') + '>☑ Checkbox</option>' +
                '<option value="radio"'    + (saved==='radio'   ?' selected':'') + '>◉ Radio</option>' +
                '<option value="select"'   + (saved==='select'  ?' selected':'') + '>▾ Select dropdown</option>' +
                '</select></div>');
        });
    }
    rebuildTaxConfigRows();
    $(document).on('change', '.gen-tax-type', function () { generateShortcode(); });

    /* ── Save / Load config ── */
    var SAVE_KEY = 'apf_generator_config';
    function getChecked(sel) { var v=[]; $(sel+' input:checked').each(function(){v.push($(this).val());}); return v; }
    function collectConfig() {
        return {
            postTypes:getChecked('#gen-post-types'), taxonomies:getChecked('#gen-taxonomies'),
            taxConfig:getCurrentTaxTypes(), cols:($('.ajaxpose-col-btn.active').data('cols')||3),
            perPage:$('#gen-per-page').val(), loadType:$('#gen-load-type').val(),
            logic:$('#gen-logic').val(), placeholder:$('#gen-placeholder').val(),
            showThumb:$('#gen-show-thumb').val(), filterType:$('#gen-filter-type').val(),
            authorFilter:$('#gen-author-filter').val(), dateFilter:$('#gen-date-filter').val(),
            showSort:$('#gen-show-sort').val(), collapsible:$('#gen-collapsible').val(),
            showAuthorMeta:$('#gen-show-author-meta').val(), showDateMeta:$('#gen-show-date-meta').val(),
            dateFormat:$('#gen-date-format').val(), fallbackImg:$('#gen-fallback-image').val(),
            rtl:$('#gen-rtl').val(), exclude:$('#gen-exclude').val(), include:$('#gen-include').val(),
            excludeCat:$('#gen-exclude-cat').val(), includeCat:$('#gen-include-cat').val(),
        };
    }
    function applyConfig(cfg) {
        if (!cfg) return;
        $('#gen-post-types input').prop('checked',false).closest('.ajaxpose-multi-option').removeClass('is-selected');
        $.each(cfg.postTypes||[], function(i,v){ $('#gen-post-types input[value="'+v+'"]').prop('checked',true).closest('.ajaxpose-multi-option').addClass('is-selected'); });
        $('#gen-taxonomies input').prop('checked',false).closest('.ajaxpose-multi-option').removeClass('is-selected');
        $.each(cfg.taxonomies||[], function(i,v){ $('#gen-taxonomies input[value="'+v+'"]').prop('checked',true).closest('.ajaxpose-multi-option').addClass('is-selected'); });
        rebuildTaxConfigRows();
        $.each(cfg.taxConfig||{}, function(t,v){ $('.gen-tax-type[data-tax="'+t+'"]').val(v); });
        if (cfg.cols) { $('.ajaxpose-col-btn').removeClass('active'); $('.ajaxpose-col-btn[data-cols="'+cfg.cols+'"]').addClass('active'); }
        var map = {'#gen-per-page':'perPage','#gen-load-type':'loadType','#gen-logic':'logic','#gen-placeholder':'placeholder','#gen-show-thumb':'showThumb','#gen-filter-type':'filterType','#gen-author-filter':'authorFilter','#gen-date-filter':'dateFilter','#gen-show-sort':'showSort','#gen-collapsible':'collapsible','#gen-show-author-meta':'showAuthorMeta','#gen-show-date-meta':'showDateMeta','#gen-date-format':'dateFormat','#gen-fallback-image':'fallbackImg','#gen-rtl':'rtl','#gen-exclude':'exclude','#gen-include':'include','#gen-exclude-cat':'excludeCat','#gen-include-cat':'includeCat'};
        $.each(map, function(sel,key){ if(cfg[key]!==undefined) $(sel).val(cfg[key]); });
    }
    function flashSave(msg){ var $i=$('#apf-save-indicator'); $i.text(msg||'✓ Saved').show(); setTimeout(function(){$i.fadeOut(600);},2000); }
    $('#apf-save-config').on('click', function(){ try{localStorage.setItem(SAVE_KEY,JSON.stringify(collectConfig())); flashSave('✓ Saved');}catch(e){} });
    $('#apf-clear-config').on('click', function(){ try{localStorage.removeItem(SAVE_KEY); flashSave('Cleared');}catch(e){} });
    function loadSavedConfig(){ try{ var r=localStorage.getItem(SAVE_KEY); if(r){ applyConfig(JSON.parse(r)); $('#apf-save-indicator').text('✓ Last session restored').show(); setTimeout(function(){$('#apf-save-indicator').fadeOut(600);},3000); } }catch(e){} }

    /* ── Generate Shortcode ── */
    $(document).on('change input','#gen-per-page,#gen-load-type,#gen-logic,#gen-placeholder,#gen-show-thumb,#gen-filter-type,#gen-author-filter,#gen-date-filter,#gen-show-sort,#gen-collapsible,#gen-show-author-meta,#gen-show-date-meta,#gen-date-format,#gen-fallback-image,#gen-rtl,#gen-exclude,#gen-include,#gen-exclude-cat,#gen-include-cat', function(){ generateShortcode(); });

    function generateShortcode() {
        var postTypes   = getChecked('#gen-post-types');
        var taxonomies  = getChecked('#gen-taxonomies');
        var cols        = $('.ajaxpose-col-btn.active').data('cols')||3;
        var perPage     = parseInt($('#gen-per-page').val())||6;
        var loadType    = $('#gen-load-type').val()||'button';
        var logic       = $('#gen-logic').val()||'separate';
        var placeholder = $('#gen-placeholder').val()||'Search...';
        var showThumb   = $('#gen-show-thumb').val()||'1';
        var filterType  = $('#gen-filter-type').val()||'checkbox';
        var authorFilter= $('#gen-author-filter').val()||'0';
        var dateFilter  = $('#gen-date-filter').val()||'0';
        var showSort    = $('#gen-show-sort').val()||'1';
        var collapsible = $('#gen-collapsible').val()||'0';
        var showAuthor  = $('#gen-show-author-meta').val()||'0';
        var showDate    = $('#gen-show-date-meta').val()||'0';
        var dateFormat  = $('#gen-date-format').val()||'d-m-Y';
        var fallbackImg = $('#gen-fallback-image').val()||'';
        var rtl         = $('#gen-rtl').val()||'0';
        var exclude     = ($('#gen-exclude').val()||'').trim();
        var include     = ($('#gen-include').val()||'').trim();
        var excludeCat  = ($('#gen-exclude-cat').val()||'').trim();
        var includeCat  = ($('#gen-include-cat').val()||'').trim();

        if (!postTypes.length)  postTypes=['post'];
        if (!taxonomies.length) taxonomies=['category'];

        var taxConfig={};
        $('.gen-tax-type').each(function(){ taxConfig[$(this).data('tax')]=$(this).val(); });

        var sc='[ajaxpose_post_filter';
        sc+=' post="'+postTypes.join(',')+'"';
        sc+=' taxonomy="'+taxonomies.join(',')+'"';
        if (cols!==3)               sc+=' cols="'+cols+'"';
        if (perPage!==6)            sc+=' per_page="'+perPage+'"';
        if (filterType!=='checkbox')sc+=' filter_type="'+filterType+'"';

        // Per-taxonomy config
        var taxKeys=Object.keys(taxConfig);
        if (taxKeys.length) {
            var allSame=taxKeys.every(function(k){ return taxConfig[k]===filterType; });
            if (!allSame) sc+=" taxonomy_config='"+JSON.stringify(taxConfig)+"'";
        }

        if (loadType!=='button')    sc+=' load_type="'+loadType+'"';
        if (logic!=='separate')     sc+=' logic="'+logic+'"';
        if (authorFilter==='1')     sc+=' show_author_filter="1"';
        if (dateFilter==='1')       sc+=' show_date_filter="1"';
        if (showSort==='0')         sc+=' show_sort="0"';
        if (collapsible==='1')      sc+=' collapsible="1"';
        if (showThumb==='0')        sc+=' show_thumbnail="0"';
        if (showAuthor==='1')       sc+=' show_author_meta="1"';
        if (showDate==='1'){        sc+=' show_date_meta="1"';
            if (dateFormat!=='d-m-Y') sc+=' date_format="'+dateFormat+'"'; }
        if (fallbackImg)            sc+=' fallback_image="'+fallbackImg+'"';
        if (placeholder!=='Search...')sc+=' search_placeholder="'+placeholder+'"';
        if (rtl==='1')              sc+=' rtl="1"';
        if (exclude)                sc+=' exclude="'+exclude+'"';
        if (include)                sc+=' include="'+include+'"';
        if (excludeCat)             sc+=' exclude_category="'+excludeCat+'"';
        if (includeCat)             sc+=' include_category="'+includeCat+'"';
        sc+=']';

        $('#apf-shortcode-output').text(sc);
        try { localStorage.setItem(SAVE_KEY, JSON.stringify(collectConfig())); } catch(e) {}
    }

    /* ── Copy button ── */
    $('#apf-copy').on('click', function () {
        var $b=$(this), text=$('#apf-shortcode-output').text();
        if (navigator.clipboard) { navigator.clipboard.writeText(text).then(function(){ flash($b); }); }
        else { var $t=$('<textarea>').val(text).appendTo('body').select(); document.execCommand('copy'); $t.remove(); flash($b); }
    });
    function flash($b){ $b.text('Copied ✓').addClass('copied'); setTimeout(function(){$b.text('Copy').removeClass('copied');},2000); }

    /* ══════════════════════════════════════════════════
       Searchable Multi-Select for Exclude / Include
    ══════════════════════════════════════════════════ */
    function getAvailablePosts() {
        return (typeof window.apf_posts_list !== 'undefined' && Array.isArray(window.apf_posts_list))
            ? window.apf_posts_list
            : ((typeof apf_posts_list !== 'undefined' && Array.isArray(apf_posts_list)) ? apf_posts_list : []);
    }

    function getAvailableCategories() {
        return (typeof window.apf_categories_list !== 'undefined' && Array.isArray(window.apf_categories_list))
            ? window.apf_categories_list
            : ((typeof apf_categories_list !== 'undefined' && Array.isArray(apf_categories_list)) ? apf_categories_list : []);
    }

    function apfMsInit($wrap, hiddenId, getItemsFn, itemLabel) {
        var selected = {}; // { id: title }
        itemLabel = itemLabel || 'Item';

        var $chips    = $wrap.find('.apf-ms-chips');
        var $search   = $wrap.find('.apf-ms-search');
        var $dropdown = $wrap.find('.apf-ms-dropdown');
        var $hidden   = $('#' + hiddenId);

        function getItems() {
            if (typeof getItemsFn === 'function') return getItemsFn() || [];
            if (Array.isArray(getItemsFn)) return getItemsFn;
            return [];
        }

        function syncHidden() {
            $hidden.val(Object.keys(selected).join(','));
            generateShortcode();
        }

        function renderChips() {
            $chips.empty();
            $.each(selected, function(id, title) {
                var $chip = $('<span class="apf-ms-chip"></span>').text(title + ' #' + id);
                var $x    = $('<button type="button" class="apf-ms-chip-x">&times;</button>');
                $x.on('click', function(e) {
                    e.stopPropagation();
                    delete selected[id];
                    renderChips();
                    syncHidden();
                });
                $chip.append($x);
                $chips.append($chip);
            });
        }

        function renderDropdown(query) {
            $dropdown.empty();
            query = (query || '').toLowerCase().trim();
            var items = getItems();
            var results = items.filter(function(p) {
                if (selected[p.id]) return false;
                if (!query) return true;
                var matchTitle = (p.title || '').toLowerCase().indexOf(query) !== -1;
                var matchSlug  = (p.slug  || '').toLowerCase().indexOf(query) !== -1;
                var matchId    = String(p.id).indexOf(query) !== -1;
                var matchTax   = p.tax_label ? p.tax_label.toLowerCase().indexOf(query) !== -1 : false;
                return matchTitle || matchSlug || matchId || matchTax;
            }).slice(0, 50);

            // If query is a pure number not in list, offer manual entry
            if (!results.length && /^\d+$/.test(query)) {
                var $li = $('<li class="apf-ms-opt apf-ms-opt-manual"></li>').text('Add ID: ' + query);
                $li.on('mousedown', function(e) {
                    e.preventDefault();
                    selected[query] = itemLabel + ' #' + query;
                    renderChips(); syncHidden();
                    $search.val(''); $dropdown.hide();
                });
                $dropdown.append($li);
                $dropdown.show(); return;
            }

            if (!results.length) {
                if (query) {
                    var $liNone = $('<li class="apf-ms-opt apf-ms-opt-empty" style="color:#94a3b8;cursor:default;"></li>').text('No ' + itemLabel.toLowerCase() + 's found for "' + query + '"');
                    $dropdown.append($liNone);
                    $dropdown.show();
                } else {
                    var $liEmpty = $('<li class="apf-ms-opt apf-ms-opt-empty" style="color:#94a3b8;cursor:default;"></li>').text('No ' + itemLabel.toLowerCase() + 's available');
                    $dropdown.append($liEmpty);
                    $dropdown.show();
                }
                return;
            }

            $.each(results, function(i, p) {
                var displayLabel = p.tax_label && p.taxonomy !== 'category'
                    ? (p.title + ' [' + p.tax_label + '] (#' + p.id + ')')
                    : (p.title + ' (#' + p.id + ')');
                var chipTitle = p.tax_label && p.taxonomy !== 'category'
                    ? (p.title + ' (' + p.tax_label + ')')
                    : p.title;

                var $li = $('<li class="apf-ms-opt"></li>').text(displayLabel);
                $li.on('mousedown', function(e) {
                    e.preventDefault();
                    selected[p.id] = chipTitle;
                    renderChips(); syncHidden();
                    $search.val(''); $dropdown.hide();
                });
                $dropdown.append($li);
            });
            $dropdown.show();
        }

        $search.on('input', function() { renderDropdown($(this).val()); });
        $search.on('focus', function() { renderDropdown($(this).val()); });
        $search.on('click', function() { renderDropdown($(this).val()); });
        $search.on('blur',  function() { setTimeout(function(){ $dropdown.hide(); }, 200); });

        // Click outside
        $(document).on('click.apfms', function(e) {
            if (!$wrap.is(e.target) && !$wrap.has(e.target).length) $dropdown.hide();
        });

        // Allow clicking on chips area to focus search
        $chips.on('click', function() { $search.focus(); });

        // Load saved values from hidden input (for applyConfig)
        function loadFromHidden() {
            var val = $hidden.val();
            if (!val) {
                selected = {};
                renderChips();
                return;
            }
            var ids = val.split(',').filter(Boolean);
            selected = {};
            var items = getItems();
            $.each(ids, function(i, id) {
                id = $.trim(id);
                var found = items.filter(function(p){ return String(p.id) === id; })[0];
                if (found) {
                    selected[id] = found.tax_label && found.taxonomy !== 'category'
                        ? (found.title + ' (' + found.tax_label + ')')
                        : found.title;
                } else {
                    selected[id] = itemLabel + ' #' + id;
                }
            });
            renderChips();
        }

        // Override hidden val trigger to reload chips when applyConfig runs
        $hidden.on('apfms:reload', function() { loadFromHidden(); });

        return { loadFromHidden: loadFromHidden };
    }

    var apfMsExclude, apfMsInclude, apfMsExcludeCat, apfMsIncludeCat;
    if ($('#gen-exclude-ms').length) {
        apfMsExclude = apfMsInit($('#gen-exclude-ms'), 'gen-exclude', getAvailablePosts, 'Post');
        apfMsInclude = apfMsInit($('#gen-include-ms'), 'gen-include', getAvailablePosts, 'Post');
    }
    if ($('#gen-exclude-cat-ms').length) {
        apfMsExcludeCat = apfMsInit($('#gen-exclude-cat-ms'), 'gen-exclude-cat', getAvailableCategories, 'Category');
        apfMsIncludeCat = apfMsInit($('#gen-include-cat-ms'), 'gen-include-cat', getAvailableCategories, 'Category');
    }

    // Patch applyConfig to reload chips after setting hidden values
    var _origApplyConfig = applyConfig;
    applyConfig = function(cfg) {
        _origApplyConfig(cfg);
        if (apfMsExclude)    { apfMsExclude.loadFromHidden(); }
        if (apfMsInclude)    { apfMsInclude.loadFromHidden(); }
        if (apfMsExcludeCat) { apfMsExcludeCat.loadFromHidden(); }
        if (apfMsIncludeCat) { apfMsIncludeCat.loadFromHidden(); }
    };

    /* ── Init ── */
    if ($('#apf-shortcode-output').length) { loadSavedConfig(); generateShortcode(); }
});
