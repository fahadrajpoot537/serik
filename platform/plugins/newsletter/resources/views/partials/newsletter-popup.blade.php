<div
    class="modal fade newsletter-popup"
    id="newsletter-popup"
    tabindex="-1"
    aria-hidden="true"
    data-delay="{{ theme_option('newsletter_popup_delay', 5) }}"
    title="{{ theme_option('newsletter_popup_title') }}"
>
    @include('plugins/newsletter::partials.popup')
</div>

<script>
(function () {
    'use strict';

    // Prevent newsletter.js from scheduling a second open (was causing popup flash/reopen).
    window.__serikNewsletterPopupInline = true;

    var popupId = 'newsletter-popup';
    var cookieName = 'newsletter_popup';
    var popupWasShown = false;
    var escapeListener = null;
    var chatObserver = null;
    var savedChatStyles = null;

    function chatFrames() {
        return document.querySelectorAll('iframe[title="Chat widget"], iframe[title="chat widget"]');
    }

    function concealChatFrame(frame) {
        if (!savedChatStyles) {
            savedChatStyles = [];
        }
        var known = false;
        for (var i = 0; i < savedChatStyles.length; i++) {
            if (savedChatStyles[i].el === frame) {
                known = true;
                break;
            }
        }
        if (!known) {
            savedChatStyles.push({ el: frame, style: frame.getAttribute('style') });
        }
        if (frame.style.getPropertyValue('visibility') === 'hidden' && frame.style.getPropertyValue('pointer-events') === 'none') {
            return;
        }
        frame.style.setProperty('visibility', 'hidden', 'important');
        frame.style.setProperty('pointer-events', 'none', 'important');
    }

    function hideChatBubble() {
        chatFrames().forEach(concealChatFrame);
        if (chatObserver) {
            return;
        }
        chatObserver = new MutationObserver(function () {
            chatFrames().forEach(concealChatFrame);
        });
        chatObserver.observe(document.documentElement, {
            subtree: true,
            childList: true,
            attributes: true,
            attributeFilter: ['style', 'title']
        });
    }

    function showChatBubble() {
        if (chatObserver) {
            chatObserver.disconnect();
            chatObserver = null;
        }
        if (!savedChatStyles) {
            return;
        }
        savedChatStyles.forEach(function (item) {
            if (!item.el || !item.el.isConnected) {
                return;
            }
            if (item.style == null) {
                item.el.removeAttribute('style');
            } else {
                item.el.setAttribute('style', item.style);
            }
        });
        savedChatStyles = null;
    }

    function onEscapeKey(e) {
        if (e.key !== 'Escape' && e.key !== 'Esc') {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        hidePopup();
    }

    function bindEscape() {
        if (escapeListener) {
            return;
        }
        escapeListener = onEscapeKey;
        window.addEventListener('keydown', escapeListener, true);
    }

    function unbindEscape() {
        if (!escapeListener) {
            return;
        }
        window.removeEventListener('keydown', escapeListener, true);
        escapeListener = null;
    }

    function hasDismissCookie() {
        try {
            if (window.localStorage && localStorage.getItem('newsletter_popup_dismissed') === '1') {
                return true;
            }
        } catch (e) {}

        return document.cookie.split(';').some(function (c) {
            return c.trim().indexOf(cookieName + '=') === 0;
        });
    }

    function setDismissCookie(days) {
        var d = new Date();
        d.setTime(d.getTime() + (days * 24 * 60 * 60 * 1000));
        var secure = window.location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = cookieName + '=1; expires=' + d.toUTCString() + '; path=/; SameSite=Lax' + secure;
        try {
            if (window.localStorage) {
                localStorage.setItem('newsletter_popup_dismissed', '1');
            }
        } catch (e) {}
    }

    function showPopup() {
        var popup = document.getElementById(popupId);
        if (!popup || hasDismissCookie() || !popup.querySelector('.newsletter-popup-content')) {
            return;
        }

        popupWasShown = true;
        popup.classList.add('show');
        // Force middle-of-screen centering (beats older CSS !important rules).
        popup.style.setProperty('display', 'flex', 'important');
        popup.style.setProperty('align-items', 'center', 'important');
        popup.style.setProperty('justify-content', 'center', 'important');
        popup.style.setProperty('pointer-events', 'auto', 'important');
        popup.style.zIndex = '99999999';
        popup.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open', 'newsletter-popup-open');
        // Avoid Bootstrap scrollbar compensation shifting the whole page (CLS).
        document.body.style.paddingRight = '0';
        document.body.style.overflow = 'hidden';

        if (!document.querySelector('.newsletter-popup-backdrop')) {
            var backdrop = document.createElement('div');
            backdrop.className = 'modal-backdrop fade show newsletter-popup-backdrop';
            backdrop.style.zIndex = '99999998';
            document.body.appendChild(backdrop);
        }

        function forcePopupCenter() {
            if (!popup.classList.contains('show')) {
                return;
            }
            popup.style.setProperty('display', 'flex', 'important');
            popup.style.setProperty('align-items', 'center', 'important');
            popup.style.setProperty('justify-content', 'center', 'important');
            popup.style.setProperty('pointer-events', 'auto', 'important');
        }

        if (window.bootstrap && window.bootstrap.Modal) {
            try {
                var existing = window.bootstrap.Modal.getInstance(popup);
                if (existing) {
                    existing.dispose();
                }
                window.bootstrap.Modal.getOrCreateInstance(popup, {
                    backdrop: true,
                    keyboard: true,
                    focus: true
                }).show();
                document.body.style.paddingRight = '0';
                forcePopupCenter();
            } catch (e) {}
        }

        forcePopupCenter();
        setTimeout(forcePopupCenter, 0);
        setTimeout(forcePopupCenter, 50);

        try {
            popup.scrollTop = 0;
            var content = popup.querySelector('.modal-content');
            if (content) {
                content.scrollTop = 0;
            }
        } catch (err) {}

        bindEscape();
        hideChatBubble();
    }

    function finishHide() {
        var popup = document.getElementById(popupId);
        if (!popup) {
            return;
        }

        unbindEscape();
        showChatBubble();

        if (popupWasShown) {
            setDismissCookie(365);
        }
        popupWasShown = false;

        popup.classList.remove('show');
        popup.style.setProperty('display', 'none', 'important');
        popup.style.setProperty('pointer-events', 'none', 'important');
        popup.style.removeProperty('align-items');
        popup.style.removeProperty('justify-content');
        popup.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open', 'newsletter-popup-open');
        document.querySelectorAll('.newsletter-popup-backdrop, .modal-backdrop').forEach(function (el) {
            el.remove();
        });
        document.body.style.overflow = '';
        document.body.style.paddingRight = '';
        document.body.style.pointerEvents = '';
    }

    function hidePopup() {
        var popup = document.getElementById(popupId);
        finishHide();

        if (popup && window.bootstrap && window.bootstrap.Modal) {
            var instance = window.bootstrap.Modal.getInstance(popup);
            if (instance) {
                instance.hide();
            }
        }
    }

    function schedulePopup() {
        if (hasDismissCookie()) {
            return;
        }

        var popup = document.getElementById(popupId);
        if (!popup) {
            return;
        }

        var delay = parseInt(popup.getAttribute('data-delay'), 10);
        if (!delay || delay < 0) {
            delay = 5;
        }
        // Never open during the first paint/LCP window (mobile PSI).
        var ms = Math.max(delay * 1000, 8000);

        var run = function () {
            if (typeof window.requestIdleCallback === 'function') {
                window.requestIdleCallback(showPopup, { timeout: ms + 2000 });
            } else {
                setTimeout(showPopup, ms);
            }
        };
        setTimeout(run, ms);
    }

    function bindEvents() {
        document.addEventListener('click', function (e) {
            if (
                e.target.closest('#' + popupId + ' .js-newsletter-popup-close') ||
                e.target.closest('#' + popupId + ' [data-bs-dismiss="modal"]')
            ) {
                e.preventDefault();
                hidePopup();
                return;
            }

            if (!popupWasShown) {
                return;
            }

            if (
                e.target.id === popupId ||
                e.target.classList.contains('modal-backdrop') ||
                e.target.classList.contains('newsletter-popup-backdrop')
            ) {
                hidePopup();
            }
        });

        var popup = document.getElementById(popupId);
        if (popup) {
            popup.addEventListener('hide.bs.modal', finishHide);
            popup.addEventListener('hidden.bs.modal', finishHide);
        }
    }

    function init() {
        bindEvents();
        if (document.readyState === 'complete') {
            schedulePopup();
        } else {
            window.addEventListener('load', schedulePopup, { once: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }

    window.__showNewsletterPopup = showPopup;
    window.__hideNewsletterPopup = hidePopup;
})();
</script>
