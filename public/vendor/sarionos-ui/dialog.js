/* ============================================================================
   SARIONOS — SHARED CENTERED DIALOGS
   API:
   - window.SarionOS.ui.notice(message, options)
   - window.SarionOS.ui.alert(message, options)
   - await window.SarionOS.ui.confirm(message, options)
   - window.alert(message) is routed to centered notice
============================================================================ */

(function () {
    const nativeAlert = window.alert ? window.alert.bind(window) : null;
    const nativeConfirm = window.confirm ? window.confirm.bind(window) : null;

    let activeDialog = null;

    function ensureUiNamespace() {
        window.SarionOS = window.SarionOS || {};
        window.SarionOS.ui = window.SarionOS.ui || {};
        return window.SarionOS.ui;
    }

    function normalizeOptions(options = {}) {
        return {
            title: options.title || 'SarionOS',
            okLabel: options.okLabel || 'OK',
            cancelLabel: options.cancelLabel || 'Cancel',
            destructive: Boolean(options.destructive),
        };
    }

    function removeActiveDialog(result = false) {
        if (!activeDialog) return;

        const { overlay, resolve, keydownHandler } = activeDialog;

        document.removeEventListener('keydown', keydownHandler);
        overlay.remove();
        activeDialog = null;

        resolve(result);
    }

    function createButton(label, primary = false, destructive = false) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = label;

        button.style.border = '0';
        button.style.borderRadius = '12px';
        button.style.padding = '9px 18px';
        button.style.fontSize = '14px';
        button.style.fontWeight = '700';
        button.style.cursor = 'pointer';

        if (primary) {
            button.style.background = destructive ? '#dc2626' : '#2563eb';
            button.style.color = '#ffffff';
            button.style.boxShadow = '0 8px 18px rgba(15, 23, 42, 0.16)';
        } else {
            button.style.background = '#f3f4f6';
            button.style.color = '#374151';
        }

        return button;
    }

    function openDialog(message, options = {}, mode = 'notice') {
        const config = normalizeOptions(options);

        if (activeDialog) {
            removeActiveDialog(false);
        }

        return new Promise((resolve) => {
            const overlay = document.createElement('div');
            overlay.setAttribute('data-so-dialog-overlay', '1');
            overlay.style.position = 'fixed';
            overlay.style.inset = '0';
            overlay.style.zIndex = '999999';
            overlay.style.display = 'flex';
            overlay.style.alignItems = 'center';
            overlay.style.justifyContent = 'center';
            overlay.style.padding = '16px';
            overlay.style.background = 'rgba(15, 23, 42, 0.38)';

            const dialog = document.createElement('div');
            dialog.setAttribute('role', mode === 'confirm' ? 'alertdialog' : 'dialog');
            dialog.setAttribute('aria-modal', 'true');
            dialog.setAttribute('data-so-dialog', mode);
            dialog.style.width = 'min(430px, calc(100vw - 32px))';
            dialog.style.borderRadius = '22px';
            dialog.style.border = '1px solid rgba(229, 231, 235, 1)';
            dialog.style.background = '#ffffff';
            dialog.style.boxShadow = '0 24px 70px rgba(15, 23, 42, 0.28)';
            dialog.style.padding = '22px';
            dialog.style.fontFamily = 'Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif';

            const title = document.createElement('div');
            title.textContent = config.title;
            title.style.fontSize = '16px';
            title.style.fontWeight = '800';
            title.style.color = '#111827';

            const body = document.createElement('div');
            body.textContent = String(message || '');
            body.style.marginTop = '12px';
            body.style.fontSize = '14px';
            body.style.lineHeight = '1.6';
            body.style.color = '#374151';
            body.style.whiteSpace = 'pre-wrap';

            const actions = document.createElement('div');
            actions.style.marginTop = '22px';
            actions.style.display = 'flex';
            actions.style.justifyContent = 'flex-end';
            actions.style.gap = '10px';

            let cancelButton = null;
            if (mode === 'confirm') {
                cancelButton = createButton(config.cancelLabel, false, false);
                cancelButton.setAttribute('data-so-dialog-cancel', '1');
                actions.appendChild(cancelButton);
            }

            const okButton = createButton(config.okLabel, true, config.destructive);
            okButton.setAttribute('data-so-dialog-ok', '1');
            actions.appendChild(okButton);

            dialog.appendChild(title);
            dialog.appendChild(body);
            dialog.appendChild(actions);
            overlay.appendChild(dialog);
            document.body.appendChild(overlay);

            const keydownHandler = (event) => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    removeActiveDialog(mode === 'notice');
                    return;
                }

                if (event.key === 'Enter') {
                    event.preventDefault();
                    removeActiveDialog(true);
                }
            };

            activeDialog = { overlay, resolve, keydownHandler };

            overlay.addEventListener('click', (event) => {
                if (event.target === overlay) {
                    removeActiveDialog(mode === 'notice');
                    return;
                }

                if (event.target.closest('[data-so-dialog-ok]')) {
                    removeActiveDialog(true);
                    return;
                }

                if (event.target.closest('[data-so-dialog-cancel]')) {
                    removeActiveDialog(false);
                }
            });

            document.addEventListener('keydown', keydownHandler);
            setTimeout(() => okButton.focus(), 0);
        });
    }

    const ui = ensureUiNamespace();

    ui.notice = function notice(message, options = {}) {
        return openDialog(message, options, 'notice');
    };

    ui.alert = ui.notice;

    ui.confirm = function confirmDialog(message, options = {}) {
        return openDialog(message, options, 'confirm');
    };

    ui.nativeAlert = nativeAlert;
    ui.nativeConfirm = nativeConfirm;

    window.alert = function centeredAlert(message) {
        ui.notice(message);
    };
})();
