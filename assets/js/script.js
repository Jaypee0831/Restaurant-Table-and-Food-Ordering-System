/**
 * Bella Vista Dining - Global UI/UX Enhancements
 * Provides non-blocking toast notifications, form double-submit prevention,
 * password visibility toggles, and smooth back-to-top navigation.
 */
(() => {
    'use strict';

    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches && document.body) {
        document.body.classList.add('page-open');
    }

    // Keep the document fixed behind any active modal or popup while allowing
    // the popup's own content to scroll. Restore the exact page position on close.
    const scrollLockOwners = new Set();
    let lockedPageScrollY = 0;
    let savedBodyScrollStyles = null;
    window.bellaScrollLock = {
        lock(owner) {
            if (scrollLockOwners.has(owner)) return;
            if (scrollLockOwners.size === 0) {
                lockedPageScrollY = window.scrollY;
                savedBodyScrollStyles = {
                    position: document.body.style.position,
                    top: document.body.style.top,
                    left: document.body.style.left,
                    right: document.body.style.right,
                    width: document.body.style.width,
                    overflow: document.body.style.overflow
                };
                document.body.style.position = 'fixed';
                document.body.style.top = `-${lockedPageScrollY}px`;
                document.body.style.left = '0';
                document.body.style.right = '0';
                document.body.style.width = '100%';
                document.body.style.overflow = 'hidden';
            }
            scrollLockOwners.add(owner);
        },
        unlock(owner) {
            if (!scrollLockOwners.delete(owner) || scrollLockOwners.size > 0 || !savedBodyScrollStyles) return;
            Object.entries(savedBodyScrollStyles).forEach(([property, value]) => {
                document.body.style[property] = value;
            });
            savedBodyScrollStyles = null;
            window.scrollTo(0, lockedPageScrollY);
        }
    };

    const blockModalBackgroundScroll = (event) => {
        if (!document.body.classList.contains('modal-open')) return;
        if (event.target instanceof Element && event.target.closest('.modal-dialog')) return;
        event.preventDefault();
    };
    document.addEventListener('wheel', blockModalBackgroundScroll, { passive: false });
    document.addEventListener('touchmove', blockModalBackgroundScroll, { passive: false });

    // Preserve the viewport when an action reloads or filters the current page.
    const samePageScrollKey = `samePageScrollY:${location.pathname}`;
    const savedSamePageScroll = sessionStorage.getItem(samePageScrollKey);
    if (savedSamePageScroll !== null) {
        const restoreY = Number(savedSamePageScroll) || 0;
        sessionStorage.removeItem(samePageScrollKey);
        if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
        window.addEventListener('load', () => {
            const restorePosition = () => window.scrollTo(0, restoreY);
            requestAnimationFrame(() => requestAnimationFrame(restorePosition));
            // Reapply after layout settles so the category-filter navigation
            // cannot leave the viewport at the top after the page reloads.
            window.setTimeout(restorePosition, 120);
        }, { once: true });
    }
    const saveSamePageScroll = () => sessionStorage.setItem(samePageScrollKey, String(window.scrollY));
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || (form.target && form.target !== '_self')) return;
        if (new URL(form.action || location.href, location.href).pathname === location.pathname) saveSamePageScroll();
    }, true);

    // Give the list-management search fields consistent live filtering and
    // suggestions while retaining each page's existing GET filters.
    const searchableResultSelector = [
        'table tbody tr',
        '.customer-interactive-card', '.reservation-interactive-card',
        '.order-interactive-card', '.table-kanban-card', '.table-interactive-card'
    ].join(',');
    document.querySelectorAll('form input[name="search"]:not(#menuDishSearch)').forEach((searchInput) => {
        if (searchInput.closest('.admin-menu-search-control, .menu-search-control')) return;
        const searchForm = searchInput.closest('form');
        const resultItems = Array.from(document.querySelectorAll(searchableResultSelector)).filter((item) => {
            if (item.closest('.modal, .offcanvas')) return false;
            return Boolean(searchForm.compareDocumentPosition(item) & Node.DOCUMENT_POSITION_FOLLOWING);
        });
        if (!searchForm || resultItems.length === 0) return;

        const anchor = searchInput.closest('.input-group') || searchInput.parentElement;
        if (!anchor) return;
        anchor.classList.add('app-live-search-anchor');
        const suggestions = document.createElement('div');
        suggestions.className = 'app-live-search-suggestions';
        suggestions.setAttribute('role', 'listbox');
        suggestions.setAttribute('aria-label', 'Matching records');
        anchor.appendChild(suggestions);
        const emptyHint = document.createElement('small');
        emptyHint.className = 'app-live-search-empty d-none';
        emptyHint.textContent = 'No matching records in this list.';
        anchor.insertAdjacentElement('afterend', emptyHint);
        searchInput.setAttribute('autocomplete', 'off');
        searchInput.setAttribute('aria-expanded', 'false');

        const applyLiveSearch = () => {
            const query = searchInput.value.trim().toLocaleLowerCase();
            const matches = [];
            resultItems.forEach((item) => {
                const matchesQuery = !query || item.textContent.toLocaleLowerCase().includes(query);
                item.classList.toggle('d-none', !matchesQuery);
                const cardColumn = item.matches('tr') ? null : item.closest('[class*="col-"]');
                if (cardColumn) cardColumn.classList.toggle('d-none', !matchesQuery);
                if (matchesQuery && query) matches.push(item);
            });
            document.querySelectorAll('.table-kanban-col').forEach((column) => {
                column.classList.toggle('d-none', !column.querySelector('.table-kanban-card:not(.d-none)'));
            });
            emptyHint.classList.toggle('d-none', !query || resultItems.length === 0 || matches.length > 0);
            suggestions.replaceChildren();
            if (!query || matches.length === 0) {
                suggestions.classList.remove('is-visible');
                searchInput.setAttribute('aria-expanded', 'false');
                return;
            }

            const seen = new Set();
            matches.slice(0, 8).forEach((item) => {
                const cells = item.matches('tr') ? Array.from(item.cells) : [];
                const heading = item.querySelector('h1, h2, h3, h4, h5, h6, strong');
                const label = (heading?.textContent || cells.map(cell => cell.textContent).find(text => text.trim()) || item.textContent)
                    .replace(/\s+/g, ' ').trim();
                if (!label || seen.has(label.toLocaleLowerCase())) return;
                seen.add(label.toLocaleLowerCase());
                const option = document.createElement('button');
                option.type = 'button';
                option.className = 'app-live-search-suggestion';
                option.setAttribute('role', 'option');
                option.textContent = label;
                option.addEventListener('click', () => {
                    searchInput.value = label;
                    applyLiveSearch();
                    suggestions.classList.remove('is-visible');
                    searchInput.setAttribute('aria-expanded', 'false');
                    searchInput.focus();
                });
                suggestions.appendChild(option);
            });
            suggestions.classList.toggle('is-visible', suggestions.childElementCount > 0);
            searchInput.setAttribute('aria-expanded', String(suggestions.childElementCount > 0));
        };

        searchInput.addEventListener('input', applyLiveSearch);
        searchInput.addEventListener('focus', applyLiveSearch);
        searchInput.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                suggestions.classList.remove('is-visible');
                searchInput.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('click', (event) => {
            if (!anchor.contains(event.target)) {
                suggestions.classList.remove('is-visible');
                searchInput.setAttribute('aria-expanded', 'false');
            }
        });
        applyLiveSearch();
    });

    // Poll authenticated workspaces frequently and reload when server data changes.
    const shouldAutoRefresh = document.body.classList.contains('admin-app')
        || document.body.classList.contains('role-customer')
        || document.body.classList.contains('staff-dashboard');
    if (shouldAutoRefresh) {
        document.addEventListener('input', (event) => {
            const form = event.target.closest('form');
            if (form) form.dataset.autorefreshDirty = 'true';
        });
        document.addEventListener('change', (event) => {
            const form = event.target.closest('form');
            if (form) form.dataset.autorefreshDirty = 'true';
        });
        document.addEventListener('reset', (event) => {
            const form = event.target;
            setTimeout(() => { delete form.dataset.autorefreshDirty; }, 0);
        });

        let knownRefreshSignature = null;
        let refreshCheckInProgress = false;
        const canRefreshNow = () => {
            const active = document.activeElement;
            const editing = active && active.matches('input, textarea, select, [contenteditable="true"]');
            const modalOpen = document.querySelector('.modal.show, [role="dialog"][aria-modal="true"]');
            const formHasEdits = document.querySelector('form[data-autorefresh-dirty="true"]');
            const staffCardInUse = document.body.classList.contains('staff-dashboard')
                && document.querySelector('.kitchen-card:hover, .staff-reservation-card:hover, .kitchen-card:focus-within, .staff-reservation-card:focus-within');
            return !document.hidden && !editing && !modalOpen && !formHasEdits && !staffCardInUse;
        };
        const checkForServerChanges = async () => {
            if (refreshCheckInProgress || document.hidden) return;
            refreshCheckInProgress = true;
            const controller = new AbortController();
            const requestTimeout = window.setTimeout(() => controller.abort(), 5000);
            try {
                const response = await fetch('/Restaurant%20Management%20%26%20Table%20Reservation/refresh_state.php', {
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' },
                    signal: controller.signal
                });
                if (response.status === 401) {
                    const loginPage = document.body.classList.contains('admin-app') ? 'admin/login.php' : 'auth/login.php';
                    window.location.replace(`/Restaurant%20Management%20%26%20Table%20Reservation/${loginPage}?session_expired=1`);
                    return;
                }
                if (!response.ok) return;
                const data = await response.json();
                if (typeof data.signature !== 'string' || data.signature === '') return;
                if (!knownRefreshSignature) {
                    knownRefreshSignature = data.signature;
                    return;
                }
                if (data.signature !== knownRefreshSignature && canRefreshNow()) {
                    sessionStorage.setItem(samePageScrollKey, String(window.scrollY));
                    window.location.reload();
                }
            } catch (_) {
                // Keep the current page usable if a refresh check cannot reach the server.
            } finally {
                window.clearTimeout(requestTimeout);
                refreshCheckInProgress = false;
            }
        };

        const refreshWhenActive = () => {
            if (!document.hidden) checkForServerChanges();
        };
        checkForServerChanges();
        window.setInterval(checkForServerChanges, 1000);
        document.addEventListener('visibilitychange', refreshWhenActive);
        window.addEventListener('focus', refreshWhenActive);
        window.addEventListener('online', refreshWhenActive);
    }
    document.addEventListener('click', (event) => {
        const link = event.target.closest?.('a[href]');
        if (!link || link.target || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const destination = new URL(link.href, location.href);
        if (destination.origin === location.origin && destination.pathname === location.pathname && destination.href !== location.href && (!destination.hash || destination.hash === location.hash)) {
            saveSamePageScroll();
        }
    });

    // Keep names free of digits and mobile numbers to exactly 11 digits everywhere.
    const nameFieldPattern = /^(full_name|first_name|last_name|wallet_name|payer_name|card_name)$/i;
    const mobileFieldPattern = /^(phone|wallet_phone|payer_phone|mobile|mobile_number)$/i;
    document.querySelectorAll('input[name]').forEach((input) => {
        const fieldName = input.name;
        if (nameFieldPattern.test(fieldName)) {
            input.addEventListener('input', () => {
                const cursor = input.selectionStart;
                const cleaned = input.value.replace(/\p{N}/gu, '');
                if (cleaned !== input.value) {
                    input.value = cleaned;
                    if (cursor !== null) input.setSelectionRange(Math.max(0, cursor - 1), Math.max(0, cursor - 1));
                }
            });
        } else if (mobileFieldPattern.test(fieldName)) {
            input.maxLength = 11;
            input.minLength = 11;
            input.inputMode = 'numeric';
            input.pattern = '[0-9]{11}';
            input.title = 'Enter exactly 11 digits, with no spaces or symbols.';
            input.addEventListener('input', () => {
                const cursor = input.selectionStart;
                const cleaned = input.value.replace(/[^0-9]/g, '').slice(0, 11);
                if (cleaned !== input.value) {
                    input.value = cleaned;
                    if (cursor !== null) input.setSelectionRange(Math.min(cleaned.length, cursor), Math.min(cleaned.length, cursor));
                }
            });
        }
    });

    // ---------------------------------------------------------
    // 1. Toast Notification System (BellaToast)
    // ---------------------------------------------------------
    const ensureToastContainer = () => {
        let container = document.getElementById('bellaToastContainer');
        if (!container) {
            container = document.createElement('div');
            container.id = 'bellaToastContainer';
            container.setAttribute('aria-live', 'polite');
            container.setAttribute('aria-atomic', 'true');
            document.body.appendChild(container);
        }
        return container;
    };

    window.BellaToast = {
        show(message, type = 'info', duration = 3400) {
            const container = ensureToastContainer();
            const toast = document.createElement('div');
            toast.className = `bella-toast bella-toast-${type}`;
            toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
            toast.setAttribute('aria-atomic', 'true');

            const iconMap = {
                success: 'bi-check-circle-fill',
                error: 'bi-exclamation-triangle-fill',
                warning: 'bi-exclamation-circle-fill',
                info: 'bi-info-circle-fill'
            };
            const iconClass = iconMap[type] || iconMap.info;

            const icon = document.createElement('i');
            icon.className = `bi ${iconClass} bella-toast-icon`;
            icon.setAttribute('aria-hidden', 'true');

            const text = document.createElement('span');
            text.className = 'bella-toast-msg';
            text.textContent = message;

            const closeBtn = document.createElement('button');
            closeBtn.type = 'button';
            closeBtn.className = 'bella-toast-close';
            closeBtn.setAttribute('aria-label', 'Close');
            closeBtn.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>';
            closeBtn.addEventListener('click', () => dismissToast(toast));

            toast.appendChild(icon);
            toast.appendChild(text);
            toast.appendChild(closeBtn);
            container.appendChild(toast);

            requestAnimationFrame(() => toast.classList.add('show'));

            if (duration > 0) {
                setTimeout(() => dismissToast(toast), duration);
            }
        }
    };

    function dismissToast(toast) {
        if (!toast || toast.dataset.dismissed) return;
        toast.dataset.dismissed = '1';
        toast.classList.remove('show');
        setTimeout(() => toast.remove(), 260);
    }

    // ---------------------------------------------------------
    // 2. Global Confirmation Popup Modal (BellaConfirm)
    // ---------------------------------------------------------
    let confirmModalInstance = null;
    let confirmResolve = null;

    const ensureConfirmModal = () => {
        let modalEl = document.getElementById('bellaConfirmModal');
        if (!modalEl) {
            modalEl = document.createElement('div');
            modalEl.id = 'bellaConfirmModal';
            modalEl.className = 'modal fade';
            modalEl.tabIndex = -1;
            modalEl.setAttribute('aria-hidden', 'true');
            modalEl.setAttribute('aria-labelledby', 'bellaConfirmTitle');
            modalEl.innerHTML = `
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content border-0 shadow-lg overflow-hidden" style="border-radius: 18px;">
                        <div class="modal-header border-0 text-white px-4 py-3" style="background: linear-gradient(135deg, var(--primary-dark, #26372e), var(--primary, #364d3f));">
                            <div class="d-flex align-items-center gap-3">
                                <span id="bellaConfirmIconWrap" class="d-inline-flex align-items-center justify-content-center rounded-circle flex-shrink-0" style="width: 40px; height: 40px; background: rgba(230, 220, 184, 0.18); color: var(--tan-accent, #e6dcb8);">
                                    <i id="bellaConfirmIcon" class="bi bi-check2-circle fs-5" aria-hidden="true"></i>
                                </span>
                                <div>
                                    <span class="text-uppercase d-block fw-bold" style="font-size: 10px; letter-spacing: 1.8px; color: var(--tan-accent, #e6dcb8);">Please Confirm</span>
                                    <h5 class="modal-title font-serif fw-bold mb-0" id="bellaConfirmTitle">Confirm Action</h5>
                                </div>
                            </div>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body p-4" style="background: var(--cream-bg, #faf8f3);">
                            <div class="bg-white border rounded-4 p-3 shadow-sm">
                                <p class="mb-0 text-dark" id="bellaConfirmMessage" style="line-height: 1.55;"></p>
                            </div>
                        </div>
                        <div class="modal-footer border-0 bg-white px-4 py-3 gap-2">
                            <button type="button" class="btn btn-light border rounded-pill px-4" id="bellaConfirmCancelBtn" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-primary rounded-pill px-4 fw-semibold" id="bellaConfirmOkBtn">Confirm</button>
                        </div>
                    </div>
                </div>
            `;
            document.body.appendChild(modalEl);

            const okBtn = modalEl.querySelector('#bellaConfirmOkBtn');
            okBtn.addEventListener('click', () => {
                if (confirmResolve) {
                    const resolve = confirmResolve;
                    confirmResolve = null;
                    confirmModalInstance?.hide();
                    resolve(true);
                }
            });

            modalEl.addEventListener('hidden.bs.modal', () => {
                if (confirmResolve) {
                    const resolve = confirmResolve;
                    confirmResolve = null;
                    resolve(false);
                }
            });
        }
        return modalEl;
    };

    window.BellaConfirm = {
        show(options = {}) {
            const opts = typeof options === 'string' ? { message: options } : options;
            const title = opts.title || 'Confirm Action';
            const message = opts.message || 'Are you sure you want to proceed?';
            const confirmText = opts.confirmText || 'Confirm';
            const cancelText = opts.cancelText || 'Cancel';
            const variant = opts.variant || 'primary';

            if (typeof window.bootstrap === 'undefined' || !window.bootstrap.Modal) {
                return Promise.resolve(window.confirm(message));
            }

            if (confirmResolve) {
                confirmResolve(false);
                confirmResolve = null;
            }

            const modalEl = ensureConfirmModal();
            modalEl.querySelector('#bellaConfirmTitle').textContent = title;
            modalEl.querySelector('#bellaConfirmMessage').textContent = message;

            const cancelBtn = modalEl.querySelector('#bellaConfirmCancelBtn');
            cancelBtn.textContent = cancelText;

            const okBtn = modalEl.querySelector('#bellaConfirmOkBtn');
            okBtn.textContent = confirmText;
            const allowedVariants = ['primary', 'danger', 'success', 'warning', 'secondary', 'dark'];
            const btnVariant = allowedVariants.includes(variant) ? variant : 'primary';
            const isAdmin = document.body.classList.contains('admin-app');
            const variantClass = (btnVariant === 'primary' && !isAdmin) ? 'btn-bella-primary' : `btn-${btnVariant}`;
            okBtn.className = `btn ${variantClass} rounded-pill px-4 fw-semibold`;

            const iconEl = modalEl.querySelector('#bellaConfirmIcon');
            if (iconEl) {
                const iconByVariant = {
                    danger: 'bi-exclamation-triangle',
                    warning: 'bi-exclamation-circle',
                    success: 'bi-check-circle',
                    primary: 'bi-check2-circle'
                };
                iconEl.className = `bi ${iconByVariant[btnVariant] || 'bi-check2-circle'} fs-5`;
            }

            confirmModalInstance = window.bootstrap.Modal.getOrCreateInstance(modalEl);
            return new Promise((resolve) => {
                confirmResolve = resolve;
                confirmModalInstance.show();
            });
        }
    };

    const getConfirmOptions = (el, fallbackEl) => {
        const source = el?.dataset?.confirm ? el : fallbackEl;
        if (!source?.dataset?.confirm) return null;
        return {
            message: source.dataset.confirm,
            title: source.dataset.confirmTitle || fallbackEl?.dataset?.confirmTitle || 'Confirm Action',
            confirmText: source.dataset.confirmText || fallbackEl?.dataset?.confirmText || 'Confirm',
            cancelText: source.dataset.confirmCancel || fallbackEl?.dataset?.confirmCancel || 'Cancel',
            variant: source.dataset.confirmVariant || fallbackEl?.dataset?.confirmVariant || 'primary'
        };
    };

    document.addEventListener('click', async (event) => {
        const link = event.target.closest('a[data-confirm]');
        if (!link) return;
        event.preventDefault();
        const ok = await window.BellaConfirm.show(getConfirmOptions(link));
        if (ok && link.href) {
            window.location.href = link.href;
        }
    });

    // ---------------------------------------------------------
    // 3. Prevent Double-Submit & Show Subtle Loading State
    // ---------------------------------------------------------
    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (event.defaultPrevented) return;

        // If native validation fails, do not lock buttons or prompt
        if (!form.checkValidity()) return;

        const submitter = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
        const confirmOpts = getConfirmOptions(submitter, form);

        if (confirmOpts && form.dataset.confirmed !== '1') {
            event.preventDefault();
            event.stopImmediatePropagation();
            const ok = await window.BellaConfirm.show(confirmOpts);
            if (ok) {
                form.dataset.confirmed = '1';
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(submitter || undefined);
                } else {
                    form.submit();
                }
                setTimeout(() => { delete form.dataset.confirmed; }, 0);
            }
            return;
        }

        if (form.dataset.noLoading === 'true') return;
        if (form.method.toLowerCase() !== 'post') return;

        if (submitter && !submitter.dataset.loadingApplied) {
            // Delay disabling slightly so submitter's name/value is still included in POST payload
            setTimeout(() => {
                if (form.dataset.submitted) return;
                form.dataset.submitted = '1';
                if (submitter.tagName === 'BUTTON') {
                    submitter.dataset.originalHtml = submitter.innerHTML;
                    submitter.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Processing...';
                }
                submitter.disabled = true;
            }, 0);
        }
    });

    // ---------------------------------------------------------
    // 3. Password Visibility Toggle
    // ---------------------------------------------------------
    document.addEventListener('click', (event) => {
        const toggleBtn = event.target.closest('[data-password-toggle]');
        if (!toggleBtn) return;

        const targetSelector = toggleBtn.getAttribute('data-password-toggle');
        const input = targetSelector
            ? document.querySelector(targetSelector)
            : toggleBtn.closest('.bella-pass-wrap')?.querySelector('input');

        if (!input) return;

        const isPassword = input.type === 'password';
        input.type = isPassword ? 'text' : 'password';
        const icon = toggleBtn.querySelector('i');
        if (icon) {
            icon.className = isPassword ? 'bi bi-eye' : 'bi bi-eye-slash';
        }
        toggleBtn.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
        toggleBtn.setAttribute('aria-pressed', String(isPassword));
    });

    // ---------------------------------------------------------
    // 4. Back-to-Top Floating Button (Bottom-Left)
    // ---------------------------------------------------------
    document.addEventListener('DOMContentLoaded', () => {
        const backBtn = document.createElement('button');
        backBtn.id = 'bellaBackToTop';
        backBtn.type = 'button';
        backBtn.title = 'Back to top';
        backBtn.setAttribute('aria-label', 'Back to top');
        backBtn.innerHTML = '<i class="bi bi-arrow-up"></i>';
        backBtn.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
        document.body.appendChild(backBtn);

        const toggleBackBtn = () => {
            backBtn.classList.toggle('visible', window.scrollY > 360);
        };
        window.addEventListener('scroll', toggleBackBtn, { passive: true });
        toggleBackBtn();
    });
})();
