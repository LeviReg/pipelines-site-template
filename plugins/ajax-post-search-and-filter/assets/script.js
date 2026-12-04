jQuery(function ($) {

    function fmt(d) {
        return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0');
    }

    /* ═══════════════════════════
       CORE: load_posts
    ═══════════════════════════ */
    function load_posts(container, paged, reset, callback) {
        paged    = paged    || 1;
        reset    = reset    !== undefined ? reset : false;
        callback = callback || function(){};

        var postTypes      = container.data('post-types');
        var logic          = container.data('logic')           || 'separate';
        var perPage        = container.data('per-page')        || 6;
        var search         = container.find('.apf-search').val();
        var thumbSize      = container.data('thumb-size')      || 'medium';
        var showThumbnail  = container.data('show-thumbnail')  || '1';
        var showAuthorMeta = container.data('show-author-meta')|| '0';
        var showDateMeta   = container.data('show-date-meta')  || '0';
        var dateFormat     = container.data('date-format')     || 'd-m-Y';
        var fallbackImage  = container.data('fallback-image')  || '';
        var excludeIds     = container.data('exclude')         || '';
        var includeIds     = container.data('include')         || '';
        var excludeCatIds  = container.data('exclude-category')|| '';
        var includeCatIds  = container.data('include-category')|| '';
        var sort           = container.find('.apf-sort-select').val() || 'date_desc';

        // Taxonomy terms — checkbox + radio
        var selectedTerms = {};
        container.find('.apf-category-filter').each(function () {
            var $el  = $(this);
            var tax  = $el.data('taxonomy');
            var val  = $el.val();
            if (!val) return;
            if ($el.attr('type') === 'radio' ? $el.is(':checked') : $el.is(':checked')) {
                if (!selectedTerms[tax]) selectedTerms[tax] = [];
                selectedTerms[tax].push(val);
            }
        });

        // Select filters
        container.find('.apf-select-filter.apf-category-filter').each(function () {
            var tax = $(this).data('taxonomy');
            var val = $(this).val();
            if (!val) return;
            if (!selectedTerms[tax]) selectedTerms[tax] = [];
            if (!selectedTerms[tax].includes(val)) selectedTerms[tax].push(val);
        });

        // Author filter
        var authorIds = [];
        container.find('.apf-author-filter').each(function () {
            var $el = $(this);
            if ($el.hasClass('apf-author-select')) {
                var val = $el.val(); if (val) authorIds.push(val);
            } else if ($el.is(':checked') && $el.val()) {
                authorIds.push($el.val());
            }
        });

        // Date
        var dateAfter  = container.find('.apf-date-from').val() || '';
        var dateBefore = container.find('.apf-date-to').val()   || '';

        update_chips(container);

        var $wrap   = container.find('.apf-posts-wrap');
        var $posts  = $wrap.find('.apf-posts');
        var $loader = $wrap.find('.apf-loader-overlay');
        if ($loader.length) { $posts.hide(); $loader.show(); }
        else { $posts.css('opacity','0.35'); }

        $.ajax({
            url:      apf_data.ajax_url,
            type:     'POST',
            dataType: 'json',
            data: {
                action:           'ajaxpose_filter_posts',
                nonce:            apf_data.nonce,
                paged:            paged,
                per_page:         perPage,
                post_types:       postTypes,
                selected_terms:   selectedTerms,
                author_ids:       authorIds,
                date_after:       dateAfter,
                date_before:      dateBefore,
                sort:             sort,
                logic:            logic,
                search:           search,
                thumb_size:       thumbSize,
                show_thumbnail:   showThumbnail,
                show_author_meta: showAuthorMeta,
                show_date_meta:   showDateMeta,
                date_format:      dateFormat,
                fallback_image:   fallbackImage,
                exclude:          excludeIds,
                include:          includeIds,
                exclude_category: excludeCatIds,
                include_category: includeCatIds,
            },
            success: function (response) {
                $loader.hide();
                $posts.css('opacity','1').show();

                if (!response || typeof response !== 'object') {
                    $posts.html('<p class="apf-no-posts">Error loading posts. Please try again.</p>');
                    container.find('.apf-load-more').hide();
                    callback(); return;
                }

                if (reset) {
                    $posts.html(response.html);
                } else {
                    var html = $.trim(response.html);
                    if (html && html !== '<p class="apf-no-posts">No posts found.</p>') {
                        $posts.append(response.html);
                    } else if (paged === 1) {
                        $posts.html(response.html);
                    }
                }

                // Results count
                var found         = parseInt(response.found_posts,    10) || 0;
                var totalFiltered = parseInt(response.total_filtered, 10);
                if (isNaN(totalFiltered)) totalFiltered = found;
                if (totalFiltered < found) totalFiltered = found;

                if (found === 0) {
                    container.find('.apf-results-count').text('0 results found');
                } else if (reset) {
                    container.find('.apf-results-count').text(found + ' result' + (found!==1?'s':'') + ' out of ' + totalFiltered);
                } else {
                    var shown = $posts.find('.apf-post').length;
                    container.find('.apf-results-count').text(shown + ' result' + (shown!==1?'s':'') + ' out of ' + totalFiltered);
                }

                container.data('paged', paged + 1);

                if (container.find('.apf-load-more').length) {
                    if (paged >= response.max_pages || found === 0) container.find('.apf-load-more').hide();
                    else container.find('.apf-load-more').show();
                }

                callback();
            },
            error: function () {
                $loader.hide();
                $posts.css('opacity','1').show();
                $posts.html('<p class="apf-no-posts">Error loading posts. Please try again.</p>');
                container.find('.apf-load-more').hide();
                callback();
            }
        });
    }

    /* ═══════════════════════════
       Active filter chips
    ═══════════════════════════ */
    function update_chips(container) {
        var $chips = container.find('.apf-active-chips');
        $chips.empty();

        // Taxonomy checkbox/radio chips
        container.find('.apf-category-filter:not(.apf-select-filter):checked').each(function () {
            var $el = $(this); var val = $el.val(); if (!val) return;
            var label = $el.data('label') || val;
            var $chip = $('<span class="apf-chip"></span>').text(label);
            var $x    = $('<button class="apf-chip-remove" type="button">&times;</button>');
            $x.on('click', function () { $el.prop('checked',false); container.data('paged',1); load_posts(container,1,true); });
            $chip.append($x); $chips.append($chip);
        });

        // Select filter chips
        container.find('.apf-select-filter.apf-category-filter').each(function () {
            var $el = $(this); var val = $el.val(); if (!val) return;
            var label = $el.find('option:selected').text();
            var $chip = $('<span class="apf-chip"></span>').text(label);
            var $x    = $('<button class="apf-chip-remove" type="button">&times;</button>');
            $x.on('click', function () { $el.val(''); container.data('paged',1); load_posts(container,1,true); });
            $chip.append($x); $chips.append($chip);
        });

        // Author chips
        container.find('.apf-author-filter').each(function () {
            var $el = $(this);
            if ($el.hasClass('apf-author-select')) {
                var val = $el.val(); if (!val) return;
                var label = $el.find('option:selected').text();
                var $chip = $('<span class="apf-chip apf-chip-author"></span>').text(label);
                var $x    = $('<button class="apf-chip-remove" type="button">&times;</button>');
                $x.on('click', function () { $el.val(''); container.data('paged',1); load_posts(container,1,true); });
                $chip.append($x); $chips.append($chip);
            } else if ($el.is(':checked') && $el.val()) {
                var label = $el.closest('label').clone().children().remove().end().text().trim();
                var $chip = $('<span class="apf-chip apf-chip-author"></span>').text(label);
                var $x    = $('<button class="apf-chip-remove" type="button">&times;</button>');
                $x.on('click', function () { $el.prop('checked',false); container.data('paged',1); load_posts(container,1,true); });
                $chip.append($x); $chips.append($chip);
            }
        });

        // Date chips
        var df = container.find('.apf-date-from').val();
        var dt = container.find('.apf-date-to').val();
        if (df || dt) {
            var $chip = $('<span class="apf-chip apf-chip-date"></span>').text((df||'...') + ' → ' + (dt||'...'));
            var $x    = $('<button class="apf-chip-remove" type="button">&times;</button>');
            $x.on('click', function () { container.find('.apf-date-from,.apf-date-to').val(''); container.data('paged',1); load_posts(container,1,true); });
            $chip.append($x); $chips.append($chip);
        }
    }

    /* ═══════════════════════════
       Show More / Less
    ═══════════════════════════ */
    $(document).on('click', '.apf-show-more', function () {
        var $t  = $(this);
        var $ex = $t.prev('.apf-extra-terms');
        if ($ex.is(':visible')) { $ex.slideUp(); $t.text('+ Show More'); }
        else { $ex.slideDown(); $t.text('− Show Less'); }
    });

    /* ═══════════════════════════
       Collapsible groups
    ═══════════════════════════ */
    $(document).on('click', '.apf-toggle-label', function () {
        var $items = $(this).siblings('.apf-filter-items');
        var $icon  = $(this).find('.apf-toggle-icon');
        if ($items.is(':visible')) { $items.slideUp(200); $icon.css('transform','rotate(-90deg)'); }
        else { $items.slideDown(200); $icon.css('transform','rotate(0deg)'); }
    });

    /* ═══════════════════════════
       Init each wrapper
    ═══════════════════════════ */
    $('.apf-wrapper').each(function () {
        var $wrapper = $(this);
        $wrapper.data('paged', 1);
        load_posts($wrapper, 1, true);

        // Search debounce
        var timer;
        $wrapper.find('.apf-search').on('input', function () {
            clearTimeout(timer);
            timer = setTimeout(function () { $wrapper.data('paged',1); load_posts($wrapper,1,true); }, 350);
        });

        // Taxonomy filters (checkbox, radio)
        $wrapper.on('change', '.apf-category-filter:not(.apf-select-filter), .apf-author-filter:not(.apf-author-select)', function () {
            $wrapper.data('paged',1); load_posts($wrapper,1,true);
        });

        // Select filters
        $wrapper.on('change', '.apf-select-filter, .apf-author-select', function () {
            $wrapper.data('paged',1); load_posts($wrapper,1,true);
        });

        // Date inputs
        $wrapper.on('change', '.apf-date-from, .apf-date-to', function () {
            $wrapper.data('paged',1); load_posts($wrapper,1,true);
        });

        // Date presets
        $wrapper.on('click', '.apf-date-preset', function () {
            var preset = $(this).data('preset');
            var now = new Date(), from = new Date(), to = new Date();
            if (preset==='today')     {}
            else if(preset==='yesterday') { from.setDate(now.getDate()-1); to.setDate(now.getDate()-1); }
            else if(preset==='last7')  { from.setDate(now.getDate()-6); }
            else if(preset==='last30') { from.setDate(now.getDate()-29); }
            else if(preset==='thismonth') { from=new Date(now.getFullYear(),now.getMonth(),1); to=new Date(now.getFullYear(),now.getMonth()+1,0); }
            else if(preset==='lastmonth') { from=new Date(now.getFullYear(),now.getMonth()-1,1); to=new Date(now.getFullYear(),now.getMonth(),0); }
            else if(preset==='thisyear')  { from=new Date(now.getFullYear(),0,1); to=new Date(now.getFullYear(),11,31); }
            else if(preset==='lastyear')  { from=new Date(now.getFullYear()-1,0,1); to=new Date(now.getFullYear()-1,11,31); }
            $wrapper.find('.apf-date-from').val(fmt(from));
            $wrapper.find('.apf-date-to').val(fmt(to));
            $wrapper.find('.apf-date-preset').removeClass('active');
            $(this).addClass('active');
            $wrapper.data('paged',1); load_posts($wrapper,1,true);
        });

        // Clear dates
        $wrapper.on('click', '.apf-clear-date', function () {
            $wrapper.find('.apf-date-from,.apf-date-to').val('');
            $wrapper.find('.apf-date-preset').removeClass('active');
            $wrapper.data('paged',1); load_posts($wrapper,1,true);
        });

        // Sort
        $wrapper.on('change', '.apf-sort-select', function () {
            $wrapper.data('paged',1); load_posts($wrapper,1,true);
        });

        // Reset
        $wrapper.find('.apf-reset-btn').on('click', function () {
            $wrapper.find('.apf-category-filter,.apf-author-filter').prop('checked',false);
            $wrapper.find('.apf-select-filter,.apf-author-select').val('');
            $wrapper.find('.apf-date-from,.apf-date-to').val('');
            $wrapper.find('.apf-date-preset').removeClass('active');
            $wrapper.find('.apf-search').val('');
            $wrapper.find('.apf-sort-select').val('date_desc');
            $wrapper.data('paged',1); load_posts($wrapper,1,true);
        });

        // Load More
        $wrapper.find('.apf-load-more').on('click', function () {
            load_posts($wrapper, $wrapper.data('paged'));
        });

        // Infinite scroll
        if ($wrapper.data('load-type') === 'scroll') {
            var loading = false;
            $(window).on('scroll.apf', function () {
                if (loading) return;
                if ($(window).scrollTop()+$(window).height() >= $(document).height()-150) {
                    loading = true;
                    load_posts($wrapper, $wrapper.data('paged'), false, function(){ loading=false; });
                }
            });
        }
    });
});
