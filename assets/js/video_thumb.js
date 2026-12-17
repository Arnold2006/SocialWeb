/*
 * Private Community Website Software
 * Copyright (c) 2026 Ole Rasmussen
 *
 * Licensed under the MIT License.
 * See the LICENSE file for details.
 */
/**
 * video_thumb.js — Browser-side video thumbnail capture
 *
 * Two jobs:
 *
 * 1. Upload step — when a video is chosen in an upload form, a frame is
 *    captured in the browser and sent with the upload, so the server can
 *    store the thumbnail right away (works without FFmpeg).
 *
 * 2. Display fallback — for videos that still have no saved thumbnail,
 *    templates mark the placeholder <img> with data-video-thumb-src (video
 *    URL) and data-video-media-id (media ID).  This module grabs a frame,
 *    shows it immediately, and uploads it to
 *    modules/gallery/save_video_thumb.php so it is saved for later loads.
 */

'use strict';

(function () {

    var SELECTOR  = 'img[data-video-thumb-src]';
    var MAX_WIDTH = 640;
    var TIMEOUT   = 12000; // ms — give up after this

    /** Saved upload promises, keyed by media ID (avoid uploading twice). */
    var uploads = {};

    /** Upload form state, keyed by form element. */
    var formStates = new WeakMap();

    function baseUrl() {
        return document.querySelector('meta[name="site-url"]')?.content || '';
    }

    function csrfToken() {
        var el = document.getElementById('chat-csrf') ||
                 document.querySelector('input[name="csrf_token"]');
        return el ? (el.value || '') : '';
    }

    function isVideoFile(file) {
        if (!file) return false;
        if (file.type && file.type.indexOf('video/') === 0) return true;
        return /\.(mp4|m4v|webm|ogv|ogg|mov)$/i.test(file.name || '');
    }

    /**
     * Load $src into a hidden <video>, seek slightly into it and draw one
     * frame onto a canvas.  Resolves to the canvas, or null on failure.
     */
    function captureCanvas(src, onDone) {
        return new Promise(function (resolve) {
            var video   = document.createElement('video');
            var settled = false;
            var timer   = null;
            var target  = null; // target time; null = metadata not loaded yet

            video.muted       = true;
            video.playsInline = true;
            video.preload     = 'auto';

            function finish(canvas) {
                if (settled) return;
                settled = true;
                if (timer !== null) clearTimeout(timer);
                video.removeAttribute('src');
                try { video.load(); } catch (e) {}
                if (onDone) onDone();
                resolve(canvas || null);
            }

            function draw() {
                if (target === null) return;
                // Wait for the seek to reach the target position
                if (target > 0 && video.currentTime + 0.05 < target) return;
                if (video.readyState < 2 || !video.videoWidth || !video.videoHeight) return;
                try {
                    var scale  = Math.min(1, MAX_WIDTH / video.videoWidth);
                    var canvas = document.createElement('canvas');
                    canvas.width  = Math.max(1, Math.round(video.videoWidth * scale));
                    canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
                    canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                    finish(canvas);
                } catch (e) {
                    finish(null);
                }
            }

            video.addEventListener('loadedmetadata', function () {
                var d = isFinite(video.duration) ? video.duration : 0;
                // Seek a little into the video so the captured frame is not black
                target = d > 0.5 ? 0.5 : (d > 0 ? d / 2 : 0);
                if (target > 0) {
                    try { video.currentTime = target; } catch (e) {}
                }
            });
            video.addEventListener('loadeddata', draw);
            video.addEventListener('canplay', draw);
            video.addEventListener('seeked', draw);
            video.addEventListener('error', function () { finish(null); });

            timer = setTimeout(function () { finish(null); }, TIMEOUT);

            video.src = src;
            video.load();
        });
    }

    /** Capture a frame from a local File. Resolves to a JPEG data URL or null. */
    function captureFromFile(file) {
        return new Promise(function (resolve) {
            if (!isVideoFile(file) || !window.URL || !URL.createObjectURL) {
                resolve(null);
                return;
            }
            var url = URL.createObjectURL(file);
            captureCanvas(url, function () { URL.revokeObjectURL(url); }).then(function (canvas) {
                if (!canvas) {
                    resolve(null);
                    return;
                }
                try {
                    resolve(canvas.toDataURL('image/jpeg', 0.82));
                } catch (e) {
                    resolve(null);
                }
            });
        });
    }

    /** Upload the captured canvas as the video's thumbnail. Resolves to a URL or null. */
    function saveThumb(mediaId, canvas) {
        if (uploads[mediaId]) {
            return uploads[mediaId];
        }

        uploads[mediaId] = new Promise(function (resolve) {
            var token = csrfToken();
            if (!mediaId || !token || !canvas.toBlob) {
                resolve(null);
                return;
            }

            canvas.toBlob(function (blob) {
                if (!blob) {
                    resolve(null);
                    return;
                }

                var form = new FormData();
                form.append('csrf_token', token);
                form.append('media_id', mediaId);
                form.append('thumbnail', blob, 'thumbnail.jpg');

                fetch(baseUrl() + '/modules/gallery/save_video_thumb.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: form,
                })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    resolve(data && data.ok && data.thumb_url ? data.thumb_url : null);
                })
                .catch(function () { resolve(null); });
            }, 'image/jpeg', 0.82);
        });

        return uploads[mediaId];
    }

    /** Display fallback: capture one frame for a placeholder image. */
    function captureThumb(img) {
        var src     = img.getAttribute('data-video-thumb-src');
        var mediaId = img.getAttribute('data-video-media-id') || '';
        img.removeAttribute('data-video-thumb-src'); // run only once per image
        if (!src) return;

        captureCanvas(src).then(function (canvas) {
            if (!canvas) return;
            try {
                img.src = canvas.toDataURL('image/jpeg', 0.82);
                if (mediaId) {
                    saveThumb(mediaId, canvas).then(function (url) {
                        if (url) img.src = url;
                    });
                }
            } catch (e) {
                // Cross-origin or decode problem — keep the placeholder
            }
        });
    }

    // ── Upload-step capture ───────────────────────────────────────────────────

    /**
     * Bind a single-video upload form: capture a frame when a video is chosen
     * and write it into a hidden input so it is sent with the upload.
     *
     * @param {HTMLFormElement} form
     * @param {HTMLInputElement} fileInput
     * @param {HTMLInputElement} hiddenInput
     * @param {boolean}          interceptSubmit  Wait for a pending capture
     *                                            before a classic form submit
     */
    function bindSingleVideoForm(form, fileInput, hiddenInput, interceptSubmit) {
        var state = { promise: null, done: true };
        formStates.set(form, state);

        fileInput.addEventListener('change', function () {
            var file = fileInput.files && fileInput.files[0];
            hiddenInput.value = '';
            state.done = true;
            state.promise = null;
            if (!isVideoFile(file)) return;

            state.done = false;
            state.promise = captureFromFile(file).then(function (dataUrl) {
                if (dataUrl) hiddenInput.value = dataUrl;
                state.done = true;
                return dataUrl;
            });
        });

        if (interceptSubmit) {
            form.addEventListener('submit', function (e) {
                if (state.done || !state.promise) return;
                e.preventDefault();
                state.promise.then(function () {
                    HTMLFormElement.prototype.submit.call(form);
                });
            });
        }
    }

    /**
     * Wait for a pending upload-step capture of the given form to finish
     * and fill its hidden input.  Used by AJAX forms before building FormData.
     */
    function prepareForm(form) {
        var state = form ? formStates.get(form) : null;
        if (!state || !state.promise) return Promise.resolve();
        return state.promise.then(function () {}, function () {});
    }

    function initForms() {
        var vForm   = document.getElementById('video-upload-form');
        var vFile   = document.getElementById('video-file');
        var vHidden = document.getElementById('video-thumb-data');
        if (vForm && vFile && vHidden) {
            bindSingleVideoForm(vForm, vFile, vHidden, true);
        }

        var pForm   = document.getElementById('post-form');
        var pFile   = document.getElementById('post-image');
        var pHidden = document.getElementById('post-thumb-data');
        if (pForm && pFile && pHidden) {
            bindSingleVideoForm(pForm, pFile, pHidden, false);
        }
    }

    function init() {
        initForms();
        var imgs = document.querySelectorAll(SELECTOR);
        for (var i = 0; i < imgs.length; i++) {
            captureThumb(imgs[i]);
        }
    }

    // Public helpers (used by app.js for the gallery multi-upload)
    window.VideoThumb = {
        capture: captureFromFile,
        prepareForm: prepareForm
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

}());
