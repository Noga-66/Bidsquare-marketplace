'use strict';

/* Small progressive enhancements. Everything is optional: if JavaScript is
 * unavailable, server-rendered links, forms, and images remain unchanged. */
(function () {
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var revealSelectors = [
        '.hero-content > *',
        '.page-shell > .eyebrow',
        '.page-shell > h1',
        '.page-shell > .page-intro',
        'form#catalog-filters',
        '.product-card',
        '.product-detail-grid > *',
        '.foundation-note'
    ];
    var revealItems = [];
    revealSelectors.forEach(function (selector) {
        document.querySelectorAll(selector).forEach(function (element) {
            if (revealItems.indexOf(element) === -1) {
                element.classList.add('reveal');
                revealItems.push(element);
            }
        });
    });
    if (reduceMotion || !('IntersectionObserver' in window)) {
        revealItems.forEach(function (element) { element.classList.add('is-visible'); });
    } else {
        revealItems.forEach(function (element, index) {
            element.style.setProperty('--reveal-delay', Math.min(index * 45, 360) + 'ms');
        });
        var observer = new IntersectionObserver(function (entries, currentObserver) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                entry.target.classList.add('is-visible');
                currentObserver.unobserve(entry.target);
            });
        }, {rootMargin: '0px 0px -8% 0px', threshold: 0.08});
        revealItems.forEach(function (element) { observer.observe(element); });
    }

    /* Images are given a gentle loaded state so demo and uploaded assets do
     * not pop in abruptly. */
    document.querySelectorAll('img').forEach(function (image) {
        if (image.complete) {
            image.classList.add('is-loaded');
        } else {
            image.addEventListener('load', function () { image.classList.add('is-loaded'); }, {once: true});
        }
    });

    /* Prevent accidental double submits while preserving normal navigation. */
    document.querySelectorAll('form#catalog-filters').forEach(function (form) {
        form.addEventListener('submit', function () {
            if (form.hasAttribute('data-ajax-search')) return;
            var button = form.querySelector('button[type="submit"]');
            if (!button || button.disabled) return;
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            button.dataset.originalLabel = button.textContent;
            button.textContent = 'Loading...';
        });
    });
    // Back/forward cache restores the disabled button along with the page.
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form#catalog-filters button[data-original-label]').forEach(function (button) {
            button.disabled = false;
            button.removeAttribute('aria-busy');
            button.textContent = button.dataset.originalLabel;
            delete button.dataset.originalLabel;
        });
    });
}());

(function () {
    document.querySelectorAll('[data-hero-carousel]').forEach(function (carousel) {
        var slides = Array.prototype.slice.call(carousel.querySelectorAll('[data-hero-slide]'));
        var dots = Array.prototype.slice.call(carousel.querySelectorAll('[data-carousel-to]'));
        var dotList = carousel.querySelector('.hero-carousel-dots');
        var previous = carousel.querySelector('[data-carousel-previous]');
        var next = carousel.querySelector('[data-carousel-next]');
        var toggle = carousel.querySelector('[data-carousel-toggle]');
        if (slides.length < 2 || dots.length !== slides.length || !previous || !next || !toggle) return;

        var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var paused = Boolean(reducedMotion);
        var current = 0;
        var timer = null;

        function stopRotation() {
            if (timer !== null) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        function syncRotation() {
            stopRotation();
            if (!paused && !document.hidden && !carousel.matches(':hover') && !carousel.matches(':focus-within')) {
                timer = window.setInterval(function () {
                    showSlide(current + 1);
                }, 6500);
            }
        }

        function showSlide(index) {
            current = (index + slides.length) % slides.length;
            slides.forEach(function (slide, slideIndex) {
                slide.hidden = slideIndex !== current;
            });
            dots.forEach(function (dot, dotIndex) {
                dot.setAttribute('aria-current', dotIndex === current ? 'true' : 'false');
                dot.tabIndex = dotIndex === current ? 0 : -1;
            });
            if (dotList) {
                var activeDot = dots[current];
                var activeLeft = activeDot.offsetLeft - dotList.offsetLeft;
                if (activeLeft < dotList.scrollLeft) dotList.scrollLeft = activeLeft;
                else if (activeLeft + activeDot.offsetWidth > dotList.scrollLeft + dotList.clientWidth) {
                    dotList.scrollLeft = activeLeft + activeDot.offsetWidth - dotList.clientWidth;
                }
            }
        }

        function moveTo(index) {
            showSlide(index);
            syncRotation();
        }

        previous.addEventListener('click', function () { moveTo(current - 1); });
        next.addEventListener('click', function () { moveTo(current + 1); });
        dots.forEach(function (dot, index) {
            dot.addEventListener('click', function () { moveTo(index); });
            dot.addEventListener('keydown', function (event) {
                var destination = event.key === 'ArrowRight' ? index + 1
                    : event.key === 'ArrowLeft' ? index - 1
                    : event.key === 'Home' ? 0 : event.key === 'End' ? slides.length - 1 : null;
                if (destination === null) return;
                event.preventDefault();
                moveTo(destination);
                dots[current].focus();
            });
        });
        toggle.addEventListener('click', function () {
            paused = !paused;
            toggle.setAttribute('aria-label', paused ? 'Start automatic slide rotation' : 'Pause automatic slide rotation');
            toggle.textContent = paused ? '▶' : 'Ⅱ';
            syncRotation();
        });
        carousel.addEventListener('pointerenter', stopRotation);
        carousel.addEventListener('pointerleave', syncRotation);
        carousel.addEventListener('focusin', stopRotation);
        carousel.addEventListener('focusout', function (event) {
            if (!carousel.contains(event.relatedTarget)) syncRotation();
        });
        document.addEventListener('visibilitychange', syncRotation);

        carousel.classList.add('is-enhanced');
        showSlide(0);
        toggle.setAttribute('aria-label', paused ? 'Start automatic slide rotation' : 'Pause automatic slide rotation');
        toggle.textContent = paused ? '▶' : 'Ⅱ';
        syncRotation();
    });
}());

(function () {
    var form = document.querySelector('form[data-ajax-search]');
    if (form) {
        var results = document.querySelector('[data-catalog-items]');
        var resultsRegion = document.querySelector('#listing-results');
        var count = document.querySelector('[data-catalog-count]');
        var pagination = document.querySelector('[data-catalog-pagination]');
        var activeFilters = document.querySelector('[data-active-filters]');
        var filterCount = document.querySelector('[data-active-filter-count]');
        var pendingRequest = null;
        var pageField = form.querySelector('input[name="page"]');
        var categoryFilterKeys = [
            'q', 'type', 'condition', 'seller_id', 'min_price', 'max_price', 'ending_within',
            'sort', 'per_page', 'attr_style', 'attr_period', 'attr_material', 'attr_designer'
        ];

        function syncCategoryLinks() {
            var filters = new URLSearchParams();
            new FormData(form).forEach(function (value, key) {
                if (typeof value === 'string' && value !== '' && categoryFilterKeys.indexOf(key) !== -1) {
                    filters.set(key, value);
                }
            });
            document.querySelectorAll('.collection-branch, .category-links a, .breadcrumb a[href^="/category?slug="]').forEach(function (link) {
                var url = new URL(link.href, window.location.href);
                categoryFilterKeys.forEach(function (key) { url.searchParams.delete(key); });
                filters.forEach(function (value, key) { url.searchParams.set(key, value); });
                url.searchParams.delete('category_id');
                url.searchParams.delete('page');
                link.href = url.pathname + url.search + url.hash;
            });
        }

        function setPage(value) {
            if (value > 1) {
                if (!pageField) {
                    pageField = document.createElement('input');
                    pageField.type = 'hidden';
                    pageField.name = 'page';
                    form.appendChild(pageField);
                }
                pageField.value = String(value);
            } else if (pageField) {
                pageField.remove();
                pageField = null;
            }
        }

        function listingUrl(page) {
            var url = new URL(form.action, window.location.href);
            var params = new URLSearchParams();
            new FormData(form).forEach(function (value, key) {
                if (typeof value === 'string' && value !== '') params.append(key, value);
            });
            if (page > 1) params.set('page', String(page));
            url.search = params.toString();
            url.hash = 'listing-results';
            return url.pathname + url.search + url.hash;
        }

        function updateCount(total, page, pageSize) {
            count.textContent = '';
            if (total === 0) {
                count.textContent = '0 listings';
                return;
            }
            var first = (page - 1) * pageSize + 1;
            var last = Math.min(first + pageSize - 1, total);
            count.appendChild(document.createTextNode('Showing '));
            var range = document.createElement('strong');
            range.textContent = first + '–' + last;
            count.appendChild(range);
            count.appendChild(document.createTextNode(' of '));
            var totalNode = document.createElement('strong');
            totalNode.textContent = String(total);
            count.appendChild(totalNode);
            count.appendChild(document.createTextNode(' listings'));
        }

        function updatePagination(page, pageSize, total) {
            pagination.textContent = '';
            var pages = Math.ceil(total / pageSize);
            pagination.hidden = pages < 2;
            if (pages < 2) return;

            function addPageLink(label, targetPage) {
                var link = document.createElement('a');
                link.className = 'button button-secondary';
                link.href = listingUrl(targetPage);
                link.textContent = label;
                link.setAttribute('data-ajax-page', String(targetPage));
                pagination.appendChild(link);
            }

            if (page > 1) addPageLink('Previous', page - 1);
            var pageLabel = document.createElement('span');
            pageLabel.textContent = 'Page ' + page + ' of ' + pages;
            pagination.appendChild(pageLabel);
            if (page < pages) addPageLink('Next', page + 1);
        }

        async function search(page, updateAddress) {
            if (pendingRequest) pendingRequest.abort();
            var request = new AbortController();
            pendingRequest = request;
            setPage(page);
            var query = new URLSearchParams();
            new FormData(form).forEach(function (value, key) {
                if (typeof value === 'string' && value !== '') query.append(key, value);
            });
            query.set('page', String(page));
            resultsRegion.setAttribute('aria-busy', 'true');
            var submitButton = form.querySelector('button[type="submit"]');
            if (submitButton) submitButton.disabled = true;
            try {
                var response = await fetch('/products/ajax-search?' + query.toString(), {
                    headers: {Accept: 'application/json'},
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: request.signal
                });
                var payload = await response.json();
                if (!response.ok) throw new Error(payload.error || 'Search is temporarily unavailable.');
                results.innerHTML = payload.html;
                activeFilters.innerHTML = payload.filter_chips_html;
                var savedFilters = document.querySelector('[data-saved-filters]');
                if (savedFilters && typeof payload.saved_filters_html === 'string') {
                    savedFilters.innerHTML = payload.saved_filters_html;
                }
                document.dispatchEvent(new Event('catalog:updated'));
                filterCount.textContent = payload.filter_count ? payload.filter_count + ' active' : '';
                filterCount.hidden = !payload.filter_count;
                updateCount(payload.total, payload.page, payload.page_size);
                updatePagination(payload.page, payload.page_size, payload.total);
                var pageError = document.querySelector('[data-catalog-error]');
                if (pageError) pageError.remove();
                var oldMessage = resultsRegion.querySelector('[data-search-error]');
                if (oldMessage) oldMessage.remove();
                if (updateAddress) {
                    window.history.pushState(null, '', listingUrl(payload.page));
                    if (resultsRegion.getBoundingClientRect().top < 0) resultsRegion.scrollIntoView({block:'start'});
                }
            } catch (error) {
                if (error.name === 'AbortError') return;
                var message = document.createElement('p');
                message.className = 'notice notice-error';
                message.setAttribute('role', 'alert');
                message.setAttribute('data-search-error', '');
                message.textContent = error.message || 'Search is temporarily unavailable.';
                var oldMessage = resultsRegion.querySelector('[data-search-error]');
                if (oldMessage) oldMessage.remove();
                resultsRegion.insertBefore(message, resultsRegion.firstChild);
            } finally {
                if (pendingRequest === request) {
                    pendingRequest = null;
                    resultsRegion.setAttribute('aria-busy', 'false');
                    if (submitButton) submitButton.disabled = false;
                }
            }
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            syncCategoryLinks();
            search(1, true);
        });
        document.addEventListener('input', function (event) {
            if (event.target.form === form) syncCategoryLinks();
        });
        document.addEventListener('change', function (event) {
            if (event.target.form === form) syncCategoryLinks();
        });
        syncCategoryLinks();
        if (resultsRegion) {
            resultsRegion.addEventListener('click', function (event) {
                var link = event.target.closest('[data-ajax-page]');
                if (!link || !resultsRegion.contains(link)) return;
                event.preventDefault();
                search(Number(link.getAttribute('data-ajax-page')), true);
            });
        }
        window.addEventListener('popstate', function () { window.location.reload(); });
    }

    document.querySelectorAll('form[data-ajax-archive], form[data-ajax-delete]').forEach(function (form) {
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (form.getAttribute('aria-busy') === 'true') return;
            var archive = form.hasAttribute('data-ajax-archive');
            if (!form.querySelector('[name="confirm_archive"]') && !window.confirm(archive
                ? 'Archive this listing? It will no longer be available for purchase.'
                : 'Delete this saved search?')) return;
            var button = form.querySelector('button[type="submit"]');
            var body = new URLSearchParams(new FormData(form));
            var old = form.querySelector('[data-action-error]');
            if (old) old.remove();
            form.setAttribute('aria-busy', 'true');
            if (button) button.disabled = true;
            var fallback = archive ? 'Unable to archive the listing. Please retry.' : 'Unable to delete this search. Please retry.';
            try {
                var response = await fetch(form.action, {
                    method: 'POST',
                    headers: {Accept: 'application/json'},
                    credentials: 'same-origin',
                    cache: 'no-store',
                    body: body
                });
                if (response.redirected || !(response.headers.get('Content-Type') || '').includes('application/json')) {
                    throw new Error('Refresh this page and sign in again if needed.');
                }
                var payload = await response.json();
                if (!response.ok || (archive ? !payload.archived : !payload.deleted)) throw new Error(payload.error || fallback);
                var notice = document.createElement('p');
                notice.className = 'notice';
                notice.setAttribute('role', 'status');
                notice.textContent = payload.message;
                if (archive) {
                    var row = form.closest('[data-listing-row]');
                    var badge = document.createElement('span');
                    badge.className = 'status-pill status-archived';
                    badge.textContent = 'Archived';
                    row.querySelector('[data-listing-status]').replaceChildren(badge);
                    row.querySelector('[data-listing-actions]').replaceChildren(notice);
                } else {
                    var section = form.closest('#saved-searches');
                    form.closest('[data-saved-search]').remove();
                    section.querySelector('[data-search-feedback]').replaceChildren(notice);
                    section.querySelector('[data-empty-searches]').hidden = Boolean(section.querySelector('[data-saved-search]'));
                }
                notice.tabIndex = -1;
                notice.focus({preventScroll: true});
            } catch (error) {
                var message = document.createElement('p');
                message.className = 'notice notice-error';
                message.setAttribute('data-action-error', '');
                message.setAttribute('role', 'alert');
                message.textContent = error instanceof TypeError || error instanceof SyntaxError ? fallback : error.message;
                form.appendChild(message);
                if (button) button.disabled = false;
                form.removeAttribute('aria-busy');
            }
        });
    });
}());

document.querySelectorAll('time[data-local-time]').forEach(function (element) {
    var date = new Date(element.getAttribute('datetime'));
    if (!isNaN(date.getTime())) {
        element.textContent = date.toLocaleString(undefined, {dateStyle:'medium', timeStyle:'short'});
        element.title = date.toISOString();
    }
});
(function () {
    var badge = document.querySelector('[data-unread-count]');
    if (!badge) return;
    var timer;
    async function refresh() {
        if (document.hidden) return;
        try {
            var response = await fetch('/notifications/feed', {headers:{Accept:'application/json'}, credentials:'same-origin', cache:'no-store'});
            if (!response.ok || response.redirected) { clearInterval(timer); return; }
            var payload = await response.json();
            if (Array.isArray(payload.notifications)) {
                badge.textContent = payload.notifications.length ? '(' + payload.notifications.length + (payload.notifications.length === 100 ? '+' : '') + ')' : '';
            }
        } catch (error) { /* Existing navigation and server-rendered notifications remain usable. */ }
    }
    refresh(); timer = setInterval(refresh, 60000);
})();
