/*
 * Private Community Website Software
 * Copyright (c) 2026 Ole Rasmussen
 *
 * Licensed under the MIT License.
 * See the LICENSE file for details.
 */
/**
 * lightbox.js — Vanilla JS photo/video lightbox viewer
 *
 * Features:
 *  - Click .lightbox-trigger to open
 *  - Supports images (data-src) and videos (data-video-src)
 *  - Prev / Next navigation
 *  - Keyboard: ArrowLeft, ArrowRight, Escape
 *  - Close on overlay click
 *  - Comment / Like panel for gallery media (data-media-id present)
 */

'use strict';

(function () {
    let triggers   = [];
    let currentIdx = 0;
    let overlay    = null;
    let inner      = null;
    let imgEl      = null;
    let videoEl    = null;
    let audioEl    = null;
    let audioBox   = null;
    let audioCover = null;
    let panel      = null;
    let likeBtn    = null;
    let likeCountEl  = null;
    let commentsList = null;
    let commentForm  = null;
    let commentInput = null;
    let autoOpened   = false;  // true when the lightbox was opened automatically from a notification link
    let autoCommentId = '';    // comment id to scroll to after auto-opening (from ?goto_comment=)

    /** Return the base site URL from the meta tag */
    function baseUrl() {
        return document.querySelector('meta[name="site-url"]')?.content || '';
    }

    /** Build the overlay element */
    function buildOverlay() {
        overlay = document.createElement('div');
        overlay.id = 'lightbox-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-label', 'Media viewer');

        // Inner wrapper holds the media + optional side panel
        inner = document.createElement('div');
        inner.className = 'lightbox-inner';

        const imageWrap = document.createElement('div');
        imageWrap.className = 'lightbox-image-wrap';

        imgEl = document.createElement('img');
        imgEl.alt = '';
        imgEl.style.cursor = 'pointer';
        imgEl.title = 'Click to open in new tab';
        imgEl.addEventListener('click', (e) => {
            e.stopPropagation();
            if (imgEl.dataset.fullSrc) {
                window.open(imgEl.dataset.fullSrc, '_blank', 'noopener,noreferrer');
            }
        });

        videoEl = document.createElement('video');
        videoEl.className = 'lightbox-video';
        videoEl.controls = true;
        videoEl.preload = 'metadata';
        videoEl.style.display = 'none';
        videoEl.addEventListener('click', (e) => e.stopPropagation());

        audioBox = document.createElement('div');
        audioBox.className = 'lightbox-audio-box';
        audioBox.style.display = 'none';

        audioCover = document.createElement('img');
        audioCover.className = 'lightbox-audio-cover';
        audioCover.alt = '';

        audioEl = document.createElement('audio');
        audioEl.className = 'lightbox-audio';
        audioEl.controls = true;
        audioEl.preload = 'metadata';
        audioEl.addEventListener('click', (e) => e.stopPropagation());

        audioBox.appendChild(audioCover);
        audioBox.appendChild(audioEl);

        imageWrap.appendChild(imgEl);
        imageWrap.appendChild(videoEl);
        imageWrap.appendChild(audioBox);

        // Comment / like panel (hidden until a media-id trigger is opened)
        panel = document.createElement('div');
        panel.className = 'lightbox-panel';
        panel.style.display = 'none';

        // Panel header: like button + comment count label
        const panelHeader = document.createElement('div');
        panelHeader.className = 'lightbox-panel-header';

        likeBtn = document.createElement('button');
        likeBtn.className = 'btn-like-media';
        likeBtn.setAttribute('aria-label', 'Like media');
        likeBtn.setAttribute('type', 'button');

        likeCountEl = document.createElement('span');
        likeCountEl.className = 'media-like-count';
        likeCountEl.textContent = '0';
        likeBtn.appendChild(document.createTextNode('\u2665 '));
        likeBtn.appendChild(likeCountEl);

        likeBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            toggleMediaLike();
        });

        const commentCountText = document.createElement('span');
        commentCountText.className = 'lightbox-comment-count-text';

        // AI generated badge (shown when media is AI-generated)
        const aiBadgeEl = document.createElement('span');
        aiBadgeEl.className = 'ai-badge-lightbox';
        aiBadgeEl.textContent = 'AI';
        aiBadgeEl.title = 'AI Generated';
        aiBadgeEl.style.display = 'none';

        // Toggle AI button (shown only for the media owner)
        const aiToggleBtn = document.createElement('button');
        aiToggleBtn.className = 'btn btn-xs btn-secondary ai-toggle-btn';
        aiToggleBtn.setAttribute('type', 'button');
        aiToggleBtn.title = 'Mark as AI generated';
        aiToggleBtn.textContent = '\uD83E\uDD16 AI';
        aiToggleBtn.style.display = 'none';
        aiToggleBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            toggleAiGenerated();
        });

        // Album link button (shown when media belongs to an album)
        const albumLinkBtn = document.createElement('a');
        albumLinkBtn.className = 'btn-album-link';
        albumLinkBtn.setAttribute('aria-label', 'Go to album');
        albumLinkBtn.title = 'Go to album';
        albumLinkBtn.textContent = '🔗';
        albumLinkBtn.style.display = 'none';
        albumLinkBtn.target = '_blank';
        albumLinkBtn.rel = 'noopener noreferrer';

        panelHeader.appendChild(likeBtn);
        panelHeader.appendChild(commentCountText);
        panelHeader.appendChild(albumLinkBtn);
        panelHeader.appendChild(aiBadgeEl);
        panelHeader.appendChild(aiToggleBtn);

        // Comments list
        commentsList = document.createElement('div');
        commentsList.className = 'lightbox-comments-list';

        // Comment form
        commentForm = document.createElement('form');
        commentForm.className = 'lightbox-comment-form';

        const csrfInput = document.createElement('input');
        csrfInput.type = 'hidden';
        csrfInput.name = 'csrf_token';

        commentInput = document.createElement('input');
        commentInput.type = 'text';
        commentInput.placeholder = 'Write a comment\u2026';
        commentInput.maxLength = 1000;
        commentInput.autocomplete = 'off';
        commentInput.className = 'mention-input';
        commentInput.setAttribute('aria-label', 'Comment text');

        const commentSubmit = document.createElement('button');
        commentSubmit.type = 'submit';
        commentSubmit.className = 'btn btn-sm';
        commentSubmit.textContent = 'Post';

        // Image attach button for lightbox comments
        const commentAttachBtn = document.createElement('button');
        commentAttachBtn.type = 'button';
        commentAttachBtn.className = 'btn btn-sm btn-secondary comment-attach-image-btn';
        commentAttachBtn.title = 'Attach image';
        commentAttachBtn.textContent = '📷';

        // Image preview area for lightbox comments
        const commentImgPreview = document.createElement('div');
        commentImgPreview.className = 'comment-image-preview';
        commentImgPreview.style.display = 'none';

        commentForm.appendChild(csrfInput);
        commentForm.appendChild(commentInput);
        if (typeof createSmileyPicker === 'function') {
            commentForm.appendChild(createSmileyPicker(commentInput));
        }
        commentForm.appendChild(commentAttachBtn);
        commentForm.appendChild(commentSubmit);
        commentForm.appendChild(commentImgPreview);

        commentForm.addEventListener('submit', (e) => {
            e.preventDefault();
            e.stopPropagation();
            submitMediaComment();
        });

        panel.appendChild(panelHeader);
        panel.appendChild(commentsList);
        panel.appendChild(commentForm);

        inner.appendChild(imageWrap);
        inner.appendChild(panel);

        const controls = document.createElement('div');
        controls.className = 'lightbox-controls';

        const prevBtn = document.createElement('button');
        prevBtn.className = 'lightbox-btn';
        prevBtn.setAttribute('aria-label', 'Previous');
        prevBtn.textContent = '\u2039';
        prevBtn.addEventListener('click', (e) => { e.stopPropagation(); navigate(-1); });

        const closeBtn = document.createElement('button');
        closeBtn.className = 'lightbox-btn';
        closeBtn.setAttribute('aria-label', 'Close');
        closeBtn.textContent = '\u2715';
        closeBtn.addEventListener('click', closeLightbox);

        const openBtn = document.createElement('button');
        openBtn.className = 'lightbox-btn';
        openBtn.setAttribute('aria-label', 'Open in new tab');
        openBtn.textContent = '\u2922';
        openBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const trigger = triggers[currentIdx];
            if (!trigger) return;
            const url = trigger.dataset.videoSrc || (imgEl && imgEl.dataset.fullSrc) || trigger.href || '';
            if (url) window.open(url, '_blank', 'noopener,noreferrer');
        });

        const nextBtn = document.createElement('button');
        nextBtn.className = 'lightbox-btn';
        nextBtn.setAttribute('aria-label', 'Next');
        nextBtn.textContent = '\u203a';
        nextBtn.addEventListener('click', (e) => { e.stopPropagation(); navigate(1); });

        controls.appendChild(prevBtn);
        controls.appendChild(openBtn);
        controls.appendChild(closeBtn);
        controls.appendChild(nextBtn);

        overlay.appendChild(inner);
        overlay.appendChild(controls);

        // Close on overlay background click
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay || e.target === inner) closeLightbox();
        });

        document.body.appendChild(overlay);
    }

    function openLightbox(index) {
        if (!overlay) buildOverlay();
        currentIdx = index;
        showMedia(currentIdx);
        overlay.style.display = 'flex';
        document.body.style.overflow = 'hidden';
        overlay.focus();
    }

    function closeLightbox() {
        if (!overlay) return;
        stopVideo();
        stopAudio();
        if (autoOpened) {
            // The page was reached via a notification link that auto-opened the
            // lightbox. Navigate back so the user returns to where they were
            // (e.g. the Wall) instead of being left on the gallery page.
            // Reset the flag before navigating so that if the page is later
            // restored from bfcache and the user opens a photo manually,
            // closing it does not trigger another unwanted back-navigation.
            autoOpened = false;
            history.back();
            return;
        }
        overlay.style.display = 'none';
        document.body.style.overflow = '';
    }

    function navigate(direction) {
        stopVideo();
        stopAudio();
        currentIdx = (currentIdx + direction + triggers.length) % triggers.length;
        showMedia(currentIdx);
    }

    /** Pause and reset the lightbox video element */
    function stopVideo() {
        if (videoEl && !videoEl.paused) {
            videoEl.pause();
        }
    }

    /** Pause the lightbox audio element */
    function stopAudio() {
        if (audioEl && !audioEl.paused) {
            audioEl.pause();
        }
    }

    function showMedia(index) {
        const trigger = triggers[index];
        if (!trigger) return;

        const mediaId  = trigger.dataset.mediaId || '';
        const videoSrc = trigger.dataset.videoSrc || '';
        const audioSrc = trigger.dataset.audioSrc || '';

        if (audioSrc) {
            // — Audio mode —
            stopVideo();
            imgEl.style.display   = 'none';
            videoEl.style.display = 'none';
            audioBox.style.display = '';
            audioCover.src = trigger.dataset.src || '';
            if (audioEl.dataset.loadedSrc !== audioSrc) {
                audioEl.dataset.loadedSrc = audioSrc;
                audioEl.src = audioSrc;
                audioEl.load();
            }
        } else if (videoSrc) {
            // — Video mode —
            stopAudio();
            audioBox.style.display = 'none';
            imgEl.style.display  = 'none';
            videoEl.style.display = '';

            // Compare against stored src to avoid unnecessary reloads
            if (videoEl.dataset.loadedSrc !== videoSrc) {
                videoEl.dataset.loadedSrc = videoSrc;
                videoEl.src = videoSrc;
                videoEl.load();
            }
        } else {
            // — Image mode —
            stopAudio();
            audioBox.style.display = 'none';
            const src = trigger.dataset.src || trigger.href || '';
            videoEl.style.display = 'none';
            imgEl.style.display   = '';

            imgEl.style.opacity = '0';
            imgEl.src = src;
            // Use href (original scrubbed file) as the click-to-open full-size link,
            // falling back to the display src if href is not a real URL.
            imgEl.dataset.fullSrc = trigger.href || src;
            imgEl.onload = () => { imgEl.style.opacity = '1'; };
        }

        if (mediaId) {
            overlay.classList.add('has-panel');
            panel.style.display = 'flex';
            panel.dataset.mediaId = mediaId;
            const csrfEl = commentForm ? commentForm.querySelector('input[name="csrf_token"]') : null;
            if (csrfEl) {
                const pageCsrf = document.querySelector('input[name="csrf_token"]');
                csrfEl.value = pageCsrf ? pageCsrf.value : '';
            }
            loadMediaPanel(mediaId);
        } else {
            overlay.classList.remove('has-panel');
            panel.style.display = 'none';
            panel.dataset.mediaId = '';
        }
    }

    /** Fetch comments + like state for the given media item */
    function loadMediaPanel(mediaId) {
        commentsList.innerHTML = '<p class="lightbox-empty-comments">Loading\u2026</p>';
        likeCountEl.textContent = '0';
        likeBtn.classList.remove('liked');
        likeBtn.dataset.mediaId = mediaId;

        // Reset AI indicators
        const aiBadge = overlay.querySelector('.ai-badge-lightbox');
        const aiToggle = overlay.querySelector('.ai-toggle-btn');
        const albumLink = overlay.querySelector('.btn-album-link');
        if (aiBadge) aiBadge.style.display = 'none';
        if (aiToggle) aiToggle.style.display = 'none';
        if (albumLink) albumLink.style.display = 'none';

        fetch(baseUrl() + '/modules/gallery/get_media_comments.php?media_id=' + encodeURIComponent(mediaId), {
            credentials: 'same-origin',
        })
        .then((r) => r.json())
        .then((data) => {
            if (!data.ok) return;
            likeCountEl.textContent = data.like_count;
            likeBtn.classList.toggle('liked', data.user_liked);
            updateCommentCountText(data.comments.length);
            renderComments(data.comments);

            // AI generated indicators
            if (aiBadge) {
                aiBadge.style.display = data.is_ai_generated ? '' : 'none';
            }
            if (aiToggle && data.is_own) {
                aiToggle.style.display = '';
                aiToggle.classList.toggle('active', data.is_ai_generated);
                aiToggle.title = data.is_ai_generated ? 'Remove AI label' : 'Mark as AI generated';
            }

            // Album link
            if (albumLink && data.album_id) {
                albumLink.href = baseUrl() + '/pages/gallery.php?user_id=' + data.album_user_id + '&album=' + data.album_id;
                albumLink.style.display = '';
            }

            if (autoCommentId) {
                scrollToComment(autoCommentId);
                autoCommentId = '';
            }
        })
        .catch(() => {
            commentsList.innerHTML = '<p class="lightbox-empty-comments">Could not load comments.</p>';
        });
    }

    function renderComments(comments) {
        if (!comments.length) {
            commentsList.innerHTML = '<p class="lightbox-empty-comments">No comments yet. Be the first!</p>';
            return;
        }
        commentsList.innerHTML = '';
        comments.forEach((c) => appendComment(c));
    }

    /** Get the current user's ID from the meta tag (0 if not found) */
    function getCurrentUserId() {
        const meta = document.querySelector('meta[name="current-user-id"]');
        return meta ? parseInt(meta.content, 10) || 0 : 0;
    }

    function appendComment(c, isOwn) {
        const item = document.createElement('div');
        item.className = 'lightbox-comment-item';
        item.dataset.commentId = c.id;

        const smilified  = (typeof smilifyText === 'function') ? smilifyText(c.content) : c.content;
        const linkified  = c.content_html || ((typeof linkifyHtml === 'function') ? linkifyHtml(smilified) : escapeHtml(smilified));
        const ownComment = (isOwn !== undefined) ? isOwn : (c.user_id && c.user_id === getCurrentUserId());

        const editedBadge = c.edited ? '<span class="comment-edited">(edited)</span>' : '';
        let editBtnHtml = '';
        if (ownComment) {
            editBtnHtml = '<button type="button" class="lightbox-comment-edit-btn btn btn-xs btn-secondary" data-comment-id="' + parseInt(c.id, 10) + '">Edit</button>';
        }

        let imageHtml = '';
        if (c.image_thumb_url) {
            const thumbUrl = escapeHtml(c.image_thumb_url);
            const largeUrl = escapeHtml(c.image_large_url || c.image_thumb_url);
            imageHtml = '<a href="' + largeUrl + '" class="lightbox-trigger comment-image-trigger" data-src="' + largeUrl + '">' +
                '<img src="' + thumbUrl + '" alt="comment image" class="comment-attached-image" loading="lazy">' +
                '</a>';
        }

        item.innerHTML =
            '<a href="' + escapeHtml(c.profile_url) + '" class="lightbox-comment-avatar">' +
                '<img src="' + escapeHtml(c.avatar) + '" alt="" class="avatar avatar-small" width="28" height="28" loading="lazy">' +
            '</a>' +
            '<div class="lightbox-comment-body">' +
                '<a href="' + escapeHtml(c.profile_url) + '" class="lightbox-comment-author">' + escapeHtml(c.username) + '</a>' +
                '<span class="lightbox-comment-time">' + escapeHtml(c.time_ago) + '</span>' +
                editedBadge + editBtnHtml +
                '<p class="lightbox-comment-text" data-raw="' + escapeHtml(c.content) + '">' + linkified + '</p>' +
                imageHtml +
                '<div class="comment-footer"><button class="btn-like-comment' + (c.user_liked ? ' liked' : '') + '" data-comment-id="' + parseInt(c.id, 10) + '">\u2665 <span class="like-count">' + (parseInt(c.like_count, 10) || 0) + '</span></button></div>' +
            '</div>';

        if (ownComment) {
            const editBtn = item.querySelector('.lightbox-comment-edit-btn');
            if (editBtn) {
                editBtn.addEventListener('click', () => startLightboxCommentEdit(item));
            }
        }

        // Bind any new lightbox triggers (comment images) so they open correctly
        if (imageHtml && typeof bindNewTriggers === 'function') {
            bindNewTriggers(item);
        }

        commentsList.appendChild(item);
        commentsList.scrollTop = commentsList.scrollHeight;
    }

    /** Show inline edit form for a lightbox comment item */
    function startLightboxCommentEdit(item) {
        const body   = item.querySelector('.lightbox-comment-body');
        const textEl = item.querySelector('.lightbox-comment-text');
        const editBtn = item.querySelector('.lightbox-comment-edit-btn');
        if (!body || !textEl || item.querySelector('.comment-edit-form')) return;

        const rawContent = textEl.dataset.raw || '';
        textEl.style.display  = 'none';
        editBtn.style.display = 'none';

        const form = document.createElement('div');
        form.className = 'comment-edit-form';

        const input = document.createElement('input');
        input.type      = 'text';
        input.value     = rawContent;
        input.maxLength = 1000;

        const actions = document.createElement('div');
        actions.className = 'comment-edit-actions';

        const saveBtn = document.createElement('button');
        saveBtn.type      = 'button';
        saveBtn.className = 'btn btn-xs btn-primary';
        saveBtn.textContent = 'Save';

        const cancelBtn = document.createElement('button');
        cancelBtn.type      = 'button';
        cancelBtn.className = 'btn btn-xs btn-secondary';
        cancelBtn.textContent = 'Cancel';

        actions.appendChild(saveBtn);
        actions.appendChild(cancelBtn);
        form.appendChild(input);
        form.appendChild(actions);
        body.appendChild(form);
        input.focus();
        input.setSelectionRange(input.value.length, input.value.length);

        cancelBtn.addEventListener('click', () => {
            form.remove();
            textEl.style.display  = '';
            editBtn.style.display = '';
        });

        saveBtn.addEventListener('click', () => {
            const newContent = input.value.trim();
            if (!newContent) return;

            saveBtn.disabled   = true;
            cancelBtn.disabled = true;

            const commentId = item.dataset.commentId;
            const siteUrl   = baseUrl();
            const csrfEl    = commentForm ? commentForm.querySelector('input[name="csrf_token"]') : null;
            const csrfToken = csrfEl ? csrfEl.value : (document.querySelector('input[name="csrf_token"]')?.value || '');

            fetch(siteUrl + '/modules/wall/edit_comment.php', {
                method:      'POST',
                credentials: 'same-origin',
                headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
                body:        new URLSearchParams({ csrf_token: csrfToken, comment_id: commentId, content: newContent }),
            })
            .then((r) => r.json())
            .then((data) => {
                if (data.ok) {
                    const smilified = (typeof smilifyText === 'function') ? smilifyText(data.content) : data.content;
                    const linkified = data.content_html || ((typeof linkifyHtml === 'function') ? linkifyHtml(smilified) : escapeHtml(smilified));
                    textEl.dataset.raw   = data.content;
                    textEl.innerHTML     = linkified;
                    textEl.style.display = '';
                    editBtn.style.display = '';

                    // Add or update the "(edited)" badge
                    let editedBadge = body.querySelector('.comment-edited');
                    if (!editedBadge) {
                        editedBadge = document.createElement('span');
                        editedBadge.className   = 'comment-edited';
                        editedBadge.textContent = '(edited)';
                        editBtn.insertAdjacentElement('beforebegin', editedBadge);
                    }

                    form.remove();
                } else {
                    saveBtn.disabled   = false;
                    cancelBtn.disabled = false;
                    alert('Error: ' + (data.error || 'Could not save comment'));
                }
            })
            .catch(() => {
                saveBtn.disabled   = false;
                cancelBtn.disabled = false;
            });
        });

        input.addEventListener('keydown', (ev) => {
            if (ev.key === 'Enter')  { ev.preventDefault(); saveBtn.click(); }
            if (ev.key === 'Escape') { cancelBtn.click(); }
        });
    }

    function updateCommentCountText(count) {
        const el = panel ? panel.querySelector('.lightbox-comment-count-text') : null;
        if (el) el.textContent = count + ' comment' + (count !== 1 ? 's' : '');
    }

    /**
     * Scroll the comments list to the comment with the given id and briefly
     * highlight it so the user can see which comment was linked to.
     */
    function scrollToComment(commentId) {
        if (!commentsList || !commentId) return;
        const target = commentsList.querySelector('[data-comment-id="' + CSS.escape(String(commentId)) + '"]');
        if (!target) return;
        // Scroll within the panel's comments list directly; scrollIntoView() is
        // unreliable inside the lightbox overlay where the page body scroll is locked.
        requestAnimationFrame(function () {
            const listRect   = commentsList.getBoundingClientRect();
            const targetRect = target.getBoundingClientRect();
            commentsList.scrollTop += (targetRect.top - listRect.top) -
                ((commentsList.clientHeight - target.clientHeight) / 2);
            target.classList.add('comment-highlight');
            setTimeout(() => target.classList.remove('comment-highlight'), 2000);
        });
    }

    /** Toggle like on the currently displayed media item */
    function toggleMediaLike() {
        const mediaId = panel ? panel.dataset.mediaId : '';
        if (!mediaId) return;

        likeBtn.disabled = true;
        const csrfEl    = commentForm ? commentForm.querySelector('input[name="csrf_token"]') : null;
        const csrfToken = csrfEl ? csrfEl.value : (document.querySelector('input[name="csrf_token"]')?.value || '');

        fetch(baseUrl() + '/modules/gallery/like_media.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ csrf_token: csrfToken, media_id: mediaId }),
        })
        .then((r) => r.json())
        .then((data) => {
            if (!data.ok) return;
            likeCountEl.textContent = data.count;
            likeBtn.classList.toggle('liked', data.liked);
            updateMasonryLikeCount(mediaId, data.count);
        })
        .catch(() => {})
        .finally(() => { likeBtn.disabled = false; });
    }

    /** Toggle the AI-generated flag on the current media item */
    function toggleAiGenerated() {
        const mediaId = panel ? panel.dataset.mediaId : '';
        if (!mediaId) return;

        const aiToggle = overlay.querySelector('.ai-toggle-btn');
        const aiBadge  = overlay.querySelector('.ai-badge-lightbox');
        if (aiToggle) aiToggle.disabled = true;

        const csrfEl    = commentForm ? commentForm.querySelector('input[name="csrf_token"]') : null;
        const csrfToken = csrfEl ? csrfEl.value : (document.querySelector('input[name="csrf_token"]')?.value || '');

        fetch(baseUrl() + '/modules/gallery/toggle_ai_generated.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ csrf_token: csrfToken, media_id: mediaId }),
        })
        .then((r) => r.json())
        .then((data) => {
            if (!data.ok) return;
            if (aiBadge) aiBadge.style.display = data.is_ai_generated ? '' : 'none';
            if (aiToggle) {
                aiToggle.classList.toggle('active', data.is_ai_generated);
                aiToggle.title = data.is_ai_generated ? 'Remove AI label' : 'Mark as AI generated';
            }
            // Update the gallery grid badge
            updateMasonryAiBadge(mediaId, data.is_ai_generated);
        })
        .catch(() => {})
        .finally(() => { if (aiToggle) aiToggle.disabled = false; });
    }

    /** Update the AI badge on the masonry grid item or wall post */
    function updateMasonryAiBadge(mediaId, isAi) {
        const trigger = document.querySelector('.lightbox-trigger[data-media-id="' + mediaId + '"]');
        if (!trigger) return;
        trigger.dataset.aiGenerated = isAi ? '1' : '0';
        const item = trigger.closest('.media-item') || trigger.closest('.post-media') || trigger.closest('.post-album-thumb-wrap');
        if (!item) return;
        let badge = item.querySelector('.ai-badge');
        if (isAi && !badge) {
            badge = document.createElement('span');
            badge.className = 'ai-badge';
            badge.textContent = 'AI';
            item.appendChild(badge);
        } else if (!isAi && badge) {
            badge.remove();
        }
    }

    /** Submit a new comment on the currently displayed media item */
    function submitMediaComment() {
        const mediaId = panel ? panel.dataset.mediaId : '';
        if (!mediaId) return;

        const content = commentInput ? commentInput.value.trim() : '';
        if (!content) return;

        const imageMediaId = (typeof commentImageState !== 'undefined' && commentForm)
            ? (commentImageState.get(commentForm) || 0)
            : 0;

        const csrfEl    = commentForm ? commentForm.querySelector('input[name="csrf_token"]') : null;
        const csrfToken = csrfEl ? csrfEl.value : (document.querySelector('input[name="csrf_token"]')?.value || '');
        const submitBtn = commentForm ? commentForm.querySelector('button[type="submit"]') : null;
        if (submitBtn) submitBtn.disabled = true;

        fetch(baseUrl() + '/modules/gallery/add_media_comment.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ csrf_token: csrfToken, media_id: mediaId, content, image_media_id: imageMediaId }),
        })
        .then((r) => r.json())
        .then((data) => {
            if (!data.ok) {
                alert('Error: ' + (data.error || 'Could not post comment'));
                return;
            }
            if (commentInput) {
                commentInput.value = '';
                commentInput.dispatchEvent(new Event('input', { bubbles: true }));
            }
            if (typeof clearCommentImagePreview === 'function' && commentForm) {
                clearCommentImagePreview(commentForm);
            }
            // Remove "no comments" placeholder if present
            const placeholder = commentsList ? commentsList.querySelector('.lightbox-empty-comments') : null;
            if (placeholder) placeholder.remove();

            appendComment(data, true);

            const currentCount = commentsList ? commentsList.querySelectorAll('.lightbox-comment-item').length : 0;
            updateCommentCountText(currentCount);
            updateMasonryCommentCount(mediaId, currentCount);
        })
        .catch(() => { alert('Failed to post comment. Please try again.'); })
        .finally(() => { if (submitBtn) submitBtn.disabled = false; });
    }

    /** Update the like count badge on the masonry thumbnail */
    function updateMasonryLikeCount(mediaId, count) {
        const trigger = document.querySelector('.lightbox-trigger[data-media-id="' + mediaId + '"]');
        if (!trigger) return;
        const mediaItem = trigger.closest('.media-item');
        if (!mediaItem) return;
        ensureStatsBadge(mediaItem, mediaId);
        const likeStat = mediaItem.querySelector('.media-stat-likes');
        if (likeStat) {
            if (count > 0) {
                likeStat.textContent = '\u2665 ' + count;
                likeStat.style.display = '';
            } else {
                likeStat.style.display = 'none';
            }
        }
    }

    /** Update the comment count badge on the masonry thumbnail */
    function updateMasonryCommentCount(mediaId, count) {
        const trigger = document.querySelector('.lightbox-trigger[data-media-id="' + mediaId + '"]');
        if (!trigger) return;
        const mediaItem = trigger.closest('.media-item');
        if (!mediaItem) return;
        ensureStatsBadge(mediaItem, mediaId);
        const commentStat = mediaItem.querySelector('.media-stat-comments');
        if (commentStat) {
            if (count > 0) {
                commentStat.textContent = '\u{1F4AC} ' + count;
                commentStat.style.display = '';
            } else {
                commentStat.style.display = 'none';
            }
        }
    }

    /**
     * Ensure a .media-stats div with like/comment spans exists on the media item.
     * Creates it (hidden) if missing so we can update counts live.
     */
    function ensureStatsBadge(mediaItem, mediaId) {
        let statsEl = mediaItem.querySelector('.media-stats');
        if (!statsEl) {
            statsEl = document.createElement('div');
            statsEl.className = 'media-stats';
            const likeStat = document.createElement('span');
            likeStat.className = 'media-stat media-stat-likes';
            likeStat.style.display = 'none';
            const commentStat = document.createElement('span');
            commentStat.className = 'media-stat media-stat-comments';
            commentStat.style.display = 'none';
            statsEl.appendChild(likeStat);
            statsEl.appendChild(commentStat);
            mediaItem.appendChild(statsEl);
        } else {
            // Ensure individual spans exist
            if (!mediaItem.querySelector('.media-stat-likes')) {
                const s = document.createElement('span');
                s.className = 'media-stat media-stat-likes';
                s.style.display = 'none';
                statsEl.prepend(s);
            }
            if (!mediaItem.querySelector('.media-stat-comments')) {
                const s = document.createElement('span');
                s.className = 'media-stat media-stat-comments';
                s.style.display = 'none';
                statsEl.appendChild(s);
            }
        }
    }

    /** Escape HTML to prevent XSS when inserting user content */
    function escapeHtml(str) {
        const div = document.createElement('div');
        div.appendChild(document.createTextNode(String(str)));
        return div.innerHTML;
    }

    /** Collect all triggers on the page */
    function collectTriggers() {
        triggers = Array.from(document.querySelectorAll('.lightbox-trigger'));
    }

    /** Bind click events to all triggers */
    function bindTriggers() {
        collectTriggers();
        triggers.forEach((el, idx) => {
            el.addEventListener('click', (e) => {
                e.preventDefault();
                openLightbox(idx);
            });
        });
    }

    /**
     * If the gallery grid has a data-open-photo attribute, automatically open
     * the lightbox for that media item (used when following a notification link).
     */
    function autoOpenPhoto() {
        const gallery = document.getElementById('lightbox-gallery');
        if (!gallery || !gallery.dataset.openPhoto) return;
        const photoId = gallery.dataset.openPhoto;
        // Escape the value for safe use in a CSS attribute selector
        const selector = '.lightbox-trigger[data-media-id="' + CSS.escape(photoId) + '"]';
        const trigger = document.querySelector(selector);
        if (!trigger) return;
        const idx = triggers.indexOf(trigger);
        if (idx !== -1) {
            autoOpened = true;
            // If a target comment was specified (e.g. ?goto_comment=123), store
            // it so that loadMediaPanel can scroll to it after loading comments.
            autoCommentId = gallery.dataset.gotoComment || '';
            openLightbox(idx);
        }
        // If idx === -1 the trigger wasn't registered by bindTriggers (unexpected);
        // in that case we don't open the lightbox to avoid showing an empty state.
    }

    /**
     * Bind click events to any new .lightbox-trigger elements found inside
     * the given container.  New triggers are appended to the existing triggers
     * array so that prev/next navigation still works across all posts.
     * Call this after dynamically inserting new post HTML (e.g. "Load More").
     */
    function bindNewTriggers(container) {
        if (!container) return;
        const newTriggers = Array.from(container.querySelectorAll('.lightbox-trigger'));
        newTriggers.forEach(el => {
            const idx = triggers.length;
            triggers.push(el);
            el.addEventListener('click', (e) => {
                e.preventDefault();
                openLightbox(idx);
            });
        });
    }

    // Keyboard navigation
    document.addEventListener('keydown', (e) => {
        if (!overlay || overlay.style.display === 'none') return;
        const activeEl = document.activeElement;
        const activeTag = activeEl && activeEl.tagName;
        const isTyping = activeTag === 'INPUT' || activeTag === 'TEXTAREA' || (activeEl && activeEl.isContentEditable);
        switch (e.key) {
            case 'ArrowLeft':  if (!isTyping) navigate(-1); break;
            case 'ArrowRight': if (!isTyping) navigate(1);  break;
            case 'Escape':     closeLightbox(); break;
        }
    });

    // Init when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => { bindTriggers(); autoOpenPhoto(); });
    } else {
        bindTriggers();
        autoOpenPhoto();
    }

    // Public API: bind lightbox triggers in dynamically loaded content
    // (e.g. "Load More" posts).
    window.lightboxBindNew = bindNewTriggers;

    /**
     * Re-initialise all triggers on the page — used when new comment images
     * are injected into the DOM by app.js comment handlers.
     */
    window.reinitLightbox = function () {
        // Find triggers not yet registered (no data-lightbox-bound attribute)
        const allTriggers = Array.from(document.querySelectorAll('.lightbox-trigger'));
        allTriggers.forEach((el) => {
            if (triggers.includes(el)) return;  // already registered
            const idx = triggers.length;
            triggers.push(el);
            el.addEventListener('click', (e) => {
                e.preventDefault();
                openLightbox(idx);
            });
        });
    };

    /**
     * Open the lightbox for an arbitrary image URL without a trigger element.
     * Used by the chat widget so that clicking a shared photo opens the viewer
     * instead of downloading the file.
     *
     * @param {string} url  Full URL of the image to display.
     */
    window.lightboxOpenUrl = function (url) {
        if (!overlay) buildOverlay();
        stopVideo();
        stopAudio();
        overlay.classList.remove('has-panel');
        panel.style.display  = 'none';
        videoEl.style.display = 'none';
        audioBox.style.display = 'none';
        imgEl.style.display   = '';
        imgEl.style.opacity   = '0';
        imgEl.src             = url;
        imgEl.dataset.fullSrc = url;
        imgEl.onload = function () { imgEl.style.opacity = '1'; };
        overlay.style.display        = 'flex';
        document.body.style.overflow = 'hidden';
        overlay.focus();
    };
})();
