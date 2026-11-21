(function () {
    'use strict';

    function install() {
        if (window.__sarionosCsrfRecoveryInstalled) return;

        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        const identityMeta = document.querySelector(
            'meta[name="sarionos-auth-subject"]'
        );

        if (!csrfMeta || !identityMeta?.content) return;

        window.__sarionosCsrfRecoveryInstalled = true;

        const subject = identityMeta.content;
        const nativeFetch = window.fetch.bind(window);
        const interval = 5 * 60 * 1000;

        let verifiedAt = 0;
        let pending = null;
        let notice = null;

        function notify(message) {
            if (!notice) {
                notice = document.createElement('div');
                notice.setAttribute('role', 'alert');
                notice.style.cssText =
                    'position:fixed;bottom:20px;right:20px;z-index:2147483647;' +
                    'max-width:430px;padding:16px;background:#fff;color:#111827;' +
                    'border:1px solid #d1d5db;border-radius:10px;' +
                    'box-shadow:0 8px 30px #0003;font:14px sans-serif';

                const text = document.createElement('div');
                text.dataset.sessionMessage = '1';

                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = 'Check session';
                button.style.cssText =
                    'margin-top:10px;padding:7px 12px;border-radius:6px;' +
                    'background:#1d4ed8;color:white';

                button.addEventListener('click', async function () {
                    try {
                        await refresh(true);
                        notice?.remove();
                        notice = null;
                    } catch {
                        notify(
                            'Session recovery failed. Sign in from another ' +
                            'tab, then return and select Check session.'
                        );
                    }
                });

                notice.append(text, button);
                document.body.appendChild(notice);
            }

            notice.querySelector('[data-session-message]').textContent =
                message;
        }

        function updateToken(token) {
            const previous = csrfMeta.content;
            csrfMeta.content = token;

            document.querySelectorAll('input[name="_token"]').forEach(
                element => { element.value = token; }
            );

            document.querySelectorAll('[data-csrf-token]').forEach(element => {
                if (element.dataset.csrfToken === previous) {
                    element.dataset.csrfToken = token;
                }
            });
        }

        async function refresh(force = false) {
            if (!force && Date.now() - verifiedAt < interval) return;
            if (pending) return pending;

            pending = (async function () {
                const response = await nativeFetch(window.location.href, {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    redirect: 'manual',
                    headers: { Accept: 'text/html' }
                });

                if (
                    !response.ok ||
                    response.type === 'opaqueredirect' ||
                    !response.headers.get('content-type')?.includes('text/html')
                ) {
                    throw new Error('Authentication refresh unavailable');
                }

                const html = new DOMParser().parseFromString(
                    await response.text(),
                    'text/html'
                );

                const refreshedSubject = html.querySelector(
                    'meta[name="sarionos-auth-subject"]'
                )?.content;

                const refreshedToken = html.querySelector(
                    'meta[name="csrf-token"]'
                )?.content;

                if (!refreshedSubject || refreshedSubject !== subject) {
                    throw new Error('Authenticated identity changed');
                }

                if (!refreshedToken) {
                    throw new Error('CSRF token unavailable');
                }

                updateToken(refreshedToken);
                verifiedAt = Date.now();
            })();

            try {
                return await pending;
            } finally {
                pending = null;
            }
        }

        function synchronizeBodyCsrfToken(body) {
            if (
                (body instanceof FormData || body instanceof URLSearchParams) &&
                body.has("_token")
            ) {
                body.set("_token", csrfMeta.content);
            }
        }

        function sameOriginMutation(url, method) {
            if (/^(GET|HEAD|OPTIONS|TRACE)$/i.test(method)) return false;

            try {
                return new URL(url, window.location.href).origin ===
                    window.location.origin;
            } catch {
                return false;
            }
        }

        window.fetch = function (input, options) {
            const method = String(
                options?.method || input?.method || 'GET'
            ).toUpperCase();

            const url = typeof input === 'string'
                ? input
                : input instanceof URL
                    ? input.href
                    : input?.url;

            if (!sameOriginMutation(url, method)) {
                return nativeFetch(input, options);
            }

            return (async function () {
                try {
                    await refresh();
                } catch (error) {
                    notify(
                        'Session verification failed. No changes were sent. ' +
                        'Check your session before repeating the action.'
                    );
                    throw error;
                }

                const headers = new Headers(
                    options?.headers || input?.headers
                );

                headers.set('X-CSRF-TOKEN', csrfMeta.content);

                let body = options?.body;

                if (body === undefined && input instanceof Request) {
                    const contentType = input.headers.get("content-type") || "";

                    if (contentType.includes("application/x-www-form-urlencoded")) {
                        const parsed = new URLSearchParams(
                            await input.clone().text()
                        );

                        if (parsed.has("_token")) {
                            parsed.set("_token", csrfMeta.content);
                            body = parsed;
                        }
                    } else if (contentType.includes("multipart/form-data")) {
                        const parsed = await input.clone().formData();

                        if (parsed.has("_token")) {
                            parsed.set("_token", csrfMeta.content);
                            body = parsed;
                            headers.delete("content-type");
                        }
                    }
                }

                synchronizeBodyCsrfToken(body);

                const response = await nativeFetch(input, {
                    ...options,
                    headers,
                    ...(body === undefined ? {} : { body })
                });

                if (response.status === 419) {
                    verifiedAt = 0;
                    notify(
                        'Session token expired. No automatic retry was made. ' +
                        'Select Check session, then repeat your action.'
                    );
                }

                return response;
            })();
        };

        const verifyingForms = new WeakSet();

        document.addEventListener('submit', function (event) {
            const form = event.target;

            if (!(form instanceof HTMLFormElement)) return;

            if (!sameOriginMutation(form.action, form.method)) return;

            if (verifyingForms.has(form)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }

            if (Date.now() - verifiedAt < interval) return;

            const submitter = event.submitter;

            event.preventDefault();
            event.stopImmediatePropagation();
            verifyingForms.add(form);

            window.dispatchEvent(
                new CustomEvent("sarionos-global-loading-reset")
            );

            refresh().then(
                () => {
                    verifyingForms.delete(form);

                    if (!form.isConnected) return;

                    if (submitter && submitter.form === form) {
                        form.requestSubmit(submitter);
                    } else {
                        form.requestSubmit();
                    }
                },
                () => {
                    verifyingForms.delete(form);

                    window.dispatchEvent(
                        new CustomEvent("sarionos-global-loading-reset")
                    );

                    notify(
                        'Session verification failed. Your form was not ' +
                        'submitted. Check your session before trying again.'
                    );
                }
            );
        }, true);

        const nativeFormSubmit = HTMLFormElement.prototype.submit;

        HTMLFormElement.prototype.submit = function () {
            const form = this;

            if (!sameOriginMutation(form.action, form.method)) {
                return nativeFormSubmit.call(form);
            }

            function submitVerified() {
                form.querySelectorAll("input[name=\"_token\"]").forEach(
                    input => { input.value = csrfMeta.content; }
                );

                return nativeFormSubmit.call(form);
            }

            if (Date.now() - verifiedAt < interval) {
                return submitVerified();
            }

            refresh().then(
                () => submitVerified(),
                () => {
                    window.dispatchEvent(
                        new CustomEvent("sarionos-global-loading-reset")
                    );

                    notify(
                        "Session verification failed. No changes were sent. " +
                        "Check your session before repeating the action."
                    );
                }
            );
        };

        function installAxios() {
            const axios = window.axios;

            if (!axios?.interceptors || axios.__sarionosCsrfRecovery) return;

            axios.__sarionosCsrfRecovery = true;

            axios.interceptors.request.use(async function (config) {
                const base = config.baseURL
                    ? new URL(config.baseURL, window.location.href)
                    : window.location.href;

                const url = new URL(config.url || '', base);

                if (!sameOriginMutation(url.href, config.method || 'get')) {
                    return config;
                }

                try {
                    await refresh();
                } catch (error) {
                    notify(
                        'Session verification failed. No changes were sent.'
                    );
                    throw error;
                }

                synchronizeBodyCsrfToken(config.data);

                if (
                    config.data &&
                    Object.getPrototypeOf(config.data) === Object.prototype &&
                    Object.prototype.hasOwnProperty.call(config.data, "_token")
                ) {
                    config.data = {
                        ...config.data,
                        _token: csrfMeta.content
                    };
                } else if (typeof config.data === "string") {
                    const raw = config.data;
                    const contentType = String(
                        config.headers?.get?.("Content-Type") ||
                        config.headers?.["Content-Type"] ||
                        config.headers?.["content-type"] ||
                        ""
                    ).toLowerCase();

                    if (contentType.includes("application/x-www-form-urlencoded")) {
                        const params = new URLSearchParams(raw);
                        if (params.has("_token")) {
                            params.set("_token", csrfMeta.content);
                            config.data = params.toString();
                        }
                    } else if (
                        contentType.includes("application/json") ||
                        raw.trimStart().startsWith("{")
                    ) {
                        try {
                            const parsed = JSON.parse(raw);
                            if (
                                parsed &&
                                !Array.isArray(parsed) &&
                                Object.prototype.hasOwnProperty.call(parsed, "_token")
                            ) {
                                parsed._token = csrfMeta.content;
                                config.data = JSON.stringify(parsed);
                            }
                        } catch {
                            // Preserve unrecognized payloads unchanged.
                        }
                    }
                }

                if (typeof config.headers?.set === 'function') {
                    config.headers.set('X-CSRF-TOKEN', csrfMeta.content);
                } else {
                    config.headers = {
                        ...config.headers,
                        'X-CSRF-TOKEN': csrfMeta.content
                    };
                }

                return config;
            });

            axios.interceptors.response.use(
                response => response,
                error => {
                    if (error.response?.status === 419) {
                        verifiedAt = 0;
                        notify(
                            'Session token expired. No automatic retry was ' +
                            'made. Check your session and repeat your action.'
                        );
                    }

                    return Promise.reject(error);
                }
            );
        }

        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) {
                refresh().catch(() => notify(
                    'Session verification failed. Check your session ' +
                    'before making changes.'
                ));
            }
        });

        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                refresh(true).catch(() => notify(
                    'Session verification failed. Check your session.'
                ));
            }
        });

        installAxios();
        document.addEventListener('DOMContentLoaded', installAxios, {
            once: true
        });
        window.addEventListener('load', installAxios, { once: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', install, {
            once: true
        });
    } else {
        install();
    }
})();
