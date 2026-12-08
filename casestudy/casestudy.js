/* ============================================================
   MS Gates UK — Case Studies: Gallery Lightbox
   Vanilla JS, zero dependencies, keyboard & touch friendly.
   ============================================================ */

(function () {
    'use strict';

    const grid = document.getElementById('galleryGrid');
    const lb = document.getElementById('csLightbox');
    if (!grid || !lb) return;

    const lbImg     = lb.querySelector('.cs-lightbox__img');
    const lbCap     = lb.querySelector('.cs-lightbox__caption');
    const btnClose  = lb.querySelector('.cs-lightbox__close');
    const btnPrev   = lb.querySelector('.cs-lightbox__prev');
    const btnNext   = lb.querySelector('.cs-lightbox__next');

    const items = Array.from(grid.querySelectorAll('.cs-gallery__item'));
    let currentIndex = -1;

    /* ===== Pre-populate caption attribute for CSS ::after (hover label) ===== */
    items.forEach(item => {
        const img = item.querySelector('img');
        if (!img) return;
        const caption = img.getAttribute('data-caption') || img.getAttribute('alt') || '';
        item.setAttribute('data-caption-display', caption);
    });

    /* ===== Open / close ===== */
    function open(index) {
        if (index < 0 || index >= items.length) return;
        currentIndex = index;
        const img = items[index].querySelector('img');
        if (!img) return;
        lbImg.src = img.currentSrc || img.src;
        lbImg.alt = img.alt || '';
        lbCap.textContent = img.getAttribute('data-caption') || img.alt || '';
        lb.classList.add('is-open');
        lb.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        btnClose.focus();
    }

    function close() {
        lb.classList.remove('is-open');
        lb.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        lbImg.src = '';
        currentIndex = -1;
    }

    function show(offset) {
        if (currentIndex < 0) return;
        const next = (currentIndex + offset + items.length) % items.length;
        open(next);
    }

    /* ===== Events: grid ===== */
    items.forEach((item, i) => {
        item.addEventListener('click', () => open(i));
        item.setAttribute('tabindex', '0');
        item.setAttribute('role', 'button');
        item.setAttribute('aria-label', item.getAttribute('data-caption-display') || 'View image');
        item.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                open(i);
            }
        });
    });

    /* ===== Events: lightbox controls ===== */
    btnClose.addEventListener('click', close);
    btnPrev.addEventListener('click', () => show(-1));
    btnNext.addEventListener('click', () => show(1));

    /* Click on backdrop closes (but not clicks on the image itself) */
    lb.addEventListener('click', (e) => {
        if (e.target === lb || e.target.classList.contains('cs-lightbox__figure')) close();
    });

    /* ===== Keyboard ===== */
    document.addEventListener('keydown', (e) => {
        if (!lb.classList.contains('is-open')) return;
        if (e.key === 'Escape')      close();
        if (e.key === 'ArrowLeft')   show(-1);
        if (e.key === 'ArrowRight')  show(1);
    });

    /* ===== Touch swipe (mobile) ===== */
    let touchStartX = 0;
    lb.addEventListener('touchstart', (e) => {
        touchStartX = e.changedTouches[0].screenX;
    }, { passive: true });

    lb.addEventListener('touchend', (e) => {
        const dx = e.changedTouches[0].screenX - touchStartX;
        if (Math.abs(dx) < 50) return;
        show(dx > 0 ? -1 : 1);
    }, { passive: true });

})();
/* ===== Video Modal — plays YouTube embeds on-page (no external navigation) ===== */
(function () {
    const modal = document.getElementById('csVideoModal');
    if (!modal) return;

    const iframe = document.getElementById('csVideoIframe');
    const closeBtn = modal.querySelector('.cs-video-modal__close');
    const cards = document.querySelectorAll('.cs-video-card[data-yt-id]');

    function openModal(videoId) {
        iframe.src = 'https://www.youtube.com/embed/' + videoId + '?autoplay=1&rel=0';
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    }

    function closeModal() {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        iframe.src = ''; // stops playback
        document.body.style.overflow = '';
    }

    cards.forEach(card => {
        card.addEventListener('click', () => openModal(card.dataset.ytId));
    });

    closeBtn.addEventListener('click', closeModal);

    // Click on dark backdrop closes (but not when clicking the video frame)
    modal.addEventListener('click', (e) => {
        if (e.target === modal) closeModal();
    });

    // Esc closes
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && modal.classList.contains('is-open')) closeModal();
    });
})();

/* ===== Configure dropdown — toggle on click (mobile-safe) ===== */
(function () {
    const dropdowns = document.querySelectorAll('.configure-dropdown');
    if (!dropdowns.length) return;

    dropdowns.forEach(dropdown => {
        const btn = dropdown.querySelector('.configure-btn');
        if (!btn) return;
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            const isOpen = dropdown.classList.contains('active');
            dropdowns.forEach(d => d.classList.remove('active'));
            if (!isOpen) dropdown.classList.add('active');
        });
    });

    document.addEventListener('click', (e) => {
        if (e.target.closest('.configure-dropdown')) return;
        dropdowns.forEach(d => d.classList.remove('active'));
    });
})();