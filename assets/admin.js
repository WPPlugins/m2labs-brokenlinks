jQuery(function($) {
    let running = false;
    $('#m2labs-bl-scan').on('click', function() {
        if (running) return;
        running = true;
        let offset = 0,
            blog = parseInt($('#m2labs-bl-site').val() || 0, 10);
        $('#m2labs-bl-progress').text('Starting scan…');

        function step() {
            $.post(M2LABS_BROKENLINKS.ajax, {
                action: 'm2labs_brokenlinks_scan_batch',
                nonce: M2LABS_BROKENLINKS.nonce,
                offset: offset,
                blog_id: blog,
                network: M2LABS_BROKENLINKS.network
            }, function(r) {
                if (!r.success) {
                    running = false;
                    $('#m2labs-bl-progress').text('Scan failed: ' + r.data);
                    return;
                }
                offset = r.data.next;
                let pct = r.data.total ? Math.round(offset / r.data.total * 100) : 100;
                $('#m2labs-bl-progress').text('Scanning ' + Math.min(offset, r.data.total) + ' / ' + r.data.total + ' (' + pct + '%)');
                if (r.data.done) {
                    $('#m2labs-bl-progress').text('Scan complete. Reloading…');
                    location.reload();
                } else step();
            }).fail(function() {
                running = false;
                $('#m2labs-bl-progress').text('Scan request failed.');
            });
        }
        step();
    });
    $('.m2labs-bl-replace').on('click', function() {
        let b = $(this),
            id = b.data('id'),
            n = b.data('new');
        if (!confirm('Replace this URL in the source content with:\n\n' + n + '\n\nWordPress revisions can be used as a rollback where enabled.')) return;
        b.prop('disabled', true);
        $.post(M2LABS_BROKENLINKS.ajax, {
            action: 'm2labs_brokenlinks_replace',
            nonce: M2LABS_BROKENLINKS.nonce,
            id: id,
            new_url: n
        }, function(r) {
            if (r.success) {
                alert('Link replaced (' + r.data.replaced + ' occurrence/s). Run Rescan to verify.');
                b.closest('tr').fadeOut();
            } else {
                alert('Replace failed: ' + r.data);
                b.prop('disabled', false);
            }
        });
    });

    function esc(v) {
        return $('<div>').text(v || '').html().replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function selectedUrl() {
        return $('.m2labs-bl-qf-candidate.selected').data('url') || $('#m2labs-bl-qf-url').val();
    }
    $(document).on('click', '.m2labs-bl-quick-fix', function() {
        let id = $(this).data('id');
        $('body').append('<div class="m2labs-bl-qf-backdrop"><div class="m2labs-bl-qf-modal"><div class="m2labs-bl-qf-head"><div><h2>Quick Fix</h2><p>Finding the best existing WordPress pages…</p></div><button class="m2labs-bl-qf-close">×</button></div><div class="m2labs-bl-qf-loading">Searching…</div></div></div>');
        $.post(M2LABS_BROKENLINKS.ajax, {
            action: 'm2labs_brokenlinks_find_replacements',
            nonce: M2LABS_BROKENLINKS.nonce,
            id: id
        }, function(r) {
            if (!r.success) {
                $('.m2labs-bl-qf-loading').text('Could not load suggestions: ' + r.data);
                return;
            }
            let d = r.data,
                h = '<div class="m2labs-bl-qf-current"><b>Broken URL</b><br><code>' + esc(d.current) + '</code>' + (d.anchor ? '<br><small>Anchor: ' + esc(d.anchor) + '</small>' : '') + '</div><h3>Suggested replacements</h3><div class="m2labs-bl-qf-list">';
            if (!d.candidates.length) h += '<p>No strong local candidates found. Choose a URL manually below.</p>';
            $.each(d.candidates, function(i, c) {
                h += '<div class="m2labs-bl-qf-candidate ' + (i === 0 ? 'selected' : '') + '" data-url="' + esc(c.url) + '"><div><strong>' + esc(c.title) + '</strong><code>' + esc(c.url) + '</code></div><span class="m2labs-bl-confidence m2labs-bl-confidence-' + esc(c.level) + '">' + c.score + '% ' + esc(c.label) + '</span></div>';
            });
            h += '</div><div class="m2labs-bl-qf-custom"><input type="url" id="m2labs-bl-qf-url" placeholder="Or paste replacement URL…"><button class="button" id="m2labs-bl-qf-use-custom">Use URL</button></div><div class="m2labs-bl-qf-actions"><button class="button button-primary m2labs-bl-qf-one">Replace in this post</button><button class="button m2labs-bl-qf-all">Replace everywhere (' + d.uses + ' scan result' + (d.uses == 1 ? '' : 's') + ')</button><button class="button m2labs-bl-qf-301">Create 301</button><button class="button m2labs-bl-qf-both">Replace everywhere + 301</button></div><p class="m2labs-bl-qf-note">Nothing is changed automatically. Review the destination before applying a fix.</p>';
            $('.m2labs-bl-qf-loading').replaceWith(h);
            $('.m2labs-bl-qf-modal').data('id', id);
        });
    });
    $(document).on('click', '.m2labs-bl-qf-close,.m2labs-bl-qf-backdrop', function(e) {
        if (e.target !== this && !$(this).hasClass('m2labs-bl-qf-close')) return;
        $('.m2labs-bl-qf-backdrop').remove();
    });
    $(document).on('click', '.m2labs-bl-qf-candidate', function() {
        $('.m2labs-bl-qf-candidate').removeClass('selected');
        $(this).addClass('selected');
        $('#m2labs-bl-qf-url').val('');
    });
    $(document).on('click', '#m2labs-bl-qf-use-custom', function(e) {
        e.preventDefault();
        if ($('#m2labs-bl-qf-url').val()) $('.m2labs-bl-qf-candidate').removeClass('selected');
    });

    function act(action, done) {
        let id = $('.m2labs-bl-qf-modal').data('id'),
            url = selectedUrl();
        if (!url) {
            alert('Select or enter a replacement URL.');
            return;
        }
        if (!confirm('Apply this change?\n\n' + url)) return;
        $.post(M2LABS_BROKENLINKS.ajax, {
            action: action,
            nonce: M2LABS_BROKENLINKS.nonce,
            id: id,
            new_url: url
        }, function(r) {
            if (!r.success) {
                alert('Action failed: ' + r.data);
                return;
            }
            done(r, url);
        });
    }
    $(document).on('click', '.m2labs-bl-qf-one', function() {
        act('m2labs_brokenlinks_replace', function(r) {
            alert('Replaced ' + r.data.replaced + ' occurrence/s in this post.');
            location.reload();
        });
    });
    $(document).on('click', '.m2labs-bl-qf-all', function() {
        act('m2labs_brokenlinks_replace_everywhere', function(r) {
            alert('Replaced ' + r.data.replaced + ' occurrence/s across ' + r.data.posts + ' post/s.');
            location.reload();
        });
    });
    $(document).on('click', '.m2labs-bl-qf-301', function() {
        act('m2labs_brokenlinks_quick_redirect', function() {
            alert('301 redirect created.');
            location.reload();
        });
    });
    $(document).on('click', '.m2labs-bl-qf-both', function() {
        let id = $('.m2labs-bl-qf-modal').data('id'),
            url = selectedUrl();
        if (!url) {
            alert('Select or enter a replacement URL.');
            return;
        }
        if (!confirm('Replace all internal occurrences AND create a 301 redirect to:\n\n' + url)) return;
        $.post(M2LABS_BROKENLINKS.ajax, {
            action: 'm2labs_brokenlinks_replace_everywhere',
            nonce: M2LABS_BROKENLINKS.nonce,
            id: id,
            new_url: url
        }, function(a) {
            if (!a.success) {
                alert('Replace failed: ' + a.data);
                return;
            }
            $.post(M2LABS_BROKENLINKS.ajax, {
                action: 'm2labs_brokenlinks_quick_redirect',
                nonce: M2LABS_BROKENLINKS.nonce,
                id: id,
                new_url: url
            }, function(b) {
                if (!b.success) {
                    alert('Links were replaced, but redirect failed: ' + b.data);
                    return;
                }
                alert('Fixed ' + a.data.replaced + ' occurrence/s in ' + a.data.posts + ' post/s and created the 301 redirect.');
                location.reload();
            });
        });
    });
});
