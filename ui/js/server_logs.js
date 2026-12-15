// DIALECTIC Server Logs viewer: lazy log loading, filters, modal view, time zone toggle and downloads.
(function () {
    const TIMEZONE_KEY = 'dialectic_server_logs_timezone';
    const UTC_MODE = 'utc';
    const LOCAL_MODE = 'local';
    const PANEL_NAME = 'dialectic';
    const currentScript = document.currentScript;
    const logPanelApiBase = (currentScript && currentScript.dataset.logPanelUrl) || 'apache2err.php';
    const diagnosticsDownloadOrigin = 'http://127.0.0.1:7135';
    const diagnosticsDownloadFrame = document.querySelector('iframe[name="diagnosticsDownloadFrame"]');
    const diagnosticsButtons = Array.from(document.querySelectorAll('.diagnostics-button'));

    function readTimezoneMode() {
        try {
            return localStorage.getItem(TIMEZONE_KEY) || UTC_MODE;
        } catch (error) {
            return UTC_MODE;
        }
    }

    let useLocalTime = readTimezoneMode() === LOCAL_MODE;
    let diagnosticsLoadingButton = null;
    let diagnosticsLoadingTimeout = null;

    function setDiagnosticsLoading(button) {
        if (diagnosticsLoadingTimeout !== null) {
            window.clearTimeout(diagnosticsLoadingTimeout);
        }

        diagnosticsLoadingButton = button;
        button.setAttribute('aria-busy', 'true');
        button.setAttribute('aria-disabled', 'true');
        diagnosticsLoadingTimeout = window.setTimeout(clearDiagnosticsLoading, 120000);
    }

    function clearDiagnosticsLoading() {
        if (diagnosticsLoadingButton) {
            diagnosticsLoadingButton.removeAttribute('aria-busy');
            diagnosticsLoadingButton.removeAttribute('aria-disabled');
        }

        if (diagnosticsLoadingTimeout !== null) {
            window.clearTimeout(diagnosticsLoadingTimeout);
        }

        diagnosticsLoadingButton = null;
        diagnosticsLoadingTimeout = null;
    }

    diagnosticsButtons.forEach((button) => {
        button.addEventListener('click', (event) => {
            if (button.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }

            setDiagnosticsLoading(button);
        });
    });

    // The launcher posts a message from the hidden download frame when its report is ready.
    window.addEventListener('message', (event) => {
        if (event.origin !== diagnosticsDownloadOrigin
            || !diagnosticsDownloadFrame
            || event.source !== diagnosticsDownloadFrame.contentWindow
            || !event.data
            || (event.data.type !== 'dwemerdistro-diagnostics-ready'
                && event.data.type !== 'dwemerdistro-diagnostics-error')) {
            return;
        }

        clearDiagnosticsLoading();
    });

    function setTimezoneMode(mode) {
        try {
            localStorage.setItem(TIMEZONE_KEY, mode);
        } catch (error) {
            // The toggle still works for this page view.
        }
    }

    function formatUtc(date) {
        const pad = (value) => String(value).padStart(2, '0');
        return date.getUTCFullYear() + '-' +
            pad(date.getUTCMonth() + 1) + '-' +
            pad(date.getUTCDate()) + ' ' +
            pad(date.getUTCHours()) + ':' +
            pad(date.getUTCMinutes()) + ':' +
            pad(date.getUTCSeconds()) + ' UTC';
    }

    function formatLocal(date) {
        return date.toLocaleString() + ' Local';
    }

    function convertTimestampElements(scope) {
        const root = scope || document;
        root.querySelectorAll('.timestamp[data-utc], .time-value[data-utc]').forEach((element) => {
            const iso = element.getAttribute('data-utc');
            if (!iso) {
                return;
            }
            const date = new Date(iso);
            if (Number.isNaN(date.getTime())) {
                return;
            }
            element.textContent = useLocalTime ? formatLocal(date) : formatUtc(date);
        });
    }

    function updateTimezoneToggleText() {
        const label = useLocalTime ? 'Timezone: Local' : 'Timezone: UTC';
        document.querySelectorAll('.tab-timezone-button').forEach((toggle) => {
            const span = toggle.querySelector('span');
            if (span) {
                span.textContent = label;
            } else {
                toggle.textContent = label;
            }
        });
    }

    async function copyTextToClipboard(text) {
        const value = String(text || '');
        if (value === '') {
            return false;
        }

        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(value);
                return true;
            }
        } catch (error) {
            // Fallback path below.
        }

        try {
            const textarea = document.createElement('textarea');
            textarea.value = value;
            textarea.setAttribute('readonly', 'readonly');
            textarea.style.position = 'fixed';
            textarea.style.top = '-9999px';
            textarea.style.left = '-9999px';
            document.body.appendChild(textarea);
            textarea.select();
            textarea.setSelectionRange(0, value.length);
            const copied = document.execCommand('copy');
            document.body.removeChild(textarea);
            return copied;
        } catch (error) {
            return false;
        }
    }

    function applySearchToContainer(container, query) {
        const q = query.trim().toLowerCase();
        container.querySelectorAll('.log-entry, tr').forEach((row) => {
            if (!q) {
                row.style.display = '';
                return;
            }
            const text = (row.textContent || '').toLowerCase();
            row.style.display = text.includes(q) ? '' : 'none';
        });
    }

    function updateLevelCounts(containerId) {
        const container = document.getElementById(containerId + '_container');
        if (!container) {
            return;
        }
        ['error', 'warn', 'info', 'debug', 'trace'].forEach((level) => {
            const countEl = document.getElementById(containerId + '_' + level + '_count');
            if (!countEl) {
                return;
            }
            const count = container.querySelectorAll('.log-entry[data-level="' + level + '"]').length;
            countEl.textContent = String(count);
        });
    }

    // Combines the level checkboxes with the card's search box.
    function applyLevelFilters(containerId) {
        const container = document.getElementById(containerId + '_container');
        if (!container) {
            return;
        }

        const queryInput = document.querySelector('.search-input[data-target="' + containerId + '_container"]');
        const query = queryInput ? (queryInput.value || '').trim().toLowerCase() : '';

        const levelEnabled = {};
        document.querySelectorAll('.level-filter[data-container="' + containerId + '"]').forEach((checkbox) => {
            levelEnabled[checkbox.dataset.level] = checkbox.checked;
        });

        container.querySelectorAll('.log-entry').forEach((entry) => {
            const level = entry.dataset.level || '';
            const levelPass = !level || !!levelEnabled[level];
            const searchPass = !query || ((entry.textContent || '').toLowerCase().includes(query));
            entry.style.display = levelPass && searchPass ? '' : 'none';
        });
    }

    async function loadLogPanel() {
        const panel = document.getElementById('tab-' + PANEL_NAME);
        const grid = panel ? panel.querySelector('[data-log-grid="' + PANEL_NAME + '"]') : null;
        if (!panel || !grid) {
            return false;
        }

        grid.setAttribute('aria-busy', 'true');
        grid.innerHTML = '<div class="info-message" role="status">Loading logs...</div>';

        try {
            const url = new URL(logPanelApiBase, window.location.href);
            url.search = '';
            url.searchParams.set('log_panel', PANEL_NAME);
            const response = await fetch(url.toString(), {
                credentials: 'same-origin',
                headers: { 'Accept': 'text/html' },
            });
            if (!response.ok) {
                throw new Error('HTTP ' + String(response.status));
            }

            grid.innerHTML = await response.text();
            initializeLogControls(grid);
            return true;
        } catch (error) {
            grid.innerHTML = '<div class="error-message" role="alert">Could not load logs. <button class="filter-btn lazy-panel-retry" type="button">Retry</button></div>';
            const retryButton = grid.querySelector('.lazy-panel-retry');
            if (retryButton) {
                retryButton.addEventListener('click', () => {
                    loadLogPanel();
                });
            }
            return false;
        } finally {
            grid.removeAttribute('aria-busy');
        }
    }

    // Saves the entries currently visible after filters and search as a text file.
    function downloadPanelLogs(panelId, prefix) {
        const panel = document.getElementById(panelId);
        if (!panel) {
            return;
        }

        const chunks = [];
        panel.querySelectorAll('.log-section').forEach((section) => {
            const titleNode = section.querySelector('.section-header h2');
            const title = titleNode ? titleNode.textContent.trim() : 'Log';
            chunks.push('==== ' + title + ' ====');
            section.querySelectorAll('.log-entry').forEach((row) => {
                if (row instanceof HTMLElement) {
                    const display = window.getComputedStyle(row).display;
                    if (display === 'none') {
                        return;
                    }
                }
                const line = String(row.textContent || '').replace(/\r?\n$/, '');
                if (line !== '') {
                    chunks.push(line);
                }
            });
            chunks.push('');
        });

        const blob = new Blob([chunks.join('\n')], { type: 'text/plain;charset=utf-8' });
        const now = new Date();
        const stamp = [
            now.getUTCFullYear(),
            String(now.getUTCMonth() + 1).padStart(2, '0'),
            String(now.getUTCDate()).padStart(2, '0'),
            String(now.getUTCHours()).padStart(2, '0'),
            String(now.getUTCMinutes()).padStart(2, '0'),
            String(now.getUTCSeconds()).padStart(2, '0')
        ].join('');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = prefix + '_logs_' + stamp + '.txt';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(link.href);
    }

    function closeToolbarMenu(menu, returnFocus) {
        if (!menu || !menu.classList.contains('open')) {
            return;
        }
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const panel = menu.querySelector('.toolbar-menu-panel');
        menu.classList.remove('open');
        if (panel) {
            panel.hidden = true;
        }
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'false');
            if (returnFocus) {
                toggle.focus();
            }
        }
    }

    function openToolbarMenu(menu) {
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const panel = menu.querySelector('.toolbar-menu-panel');
        if (!toggle || !panel) {
            return;
        }
        menu.classList.add('open');
        panel.hidden = false;
        toggle.setAttribute('aria-expanded', 'true');
        const firstItem = panel.querySelector('.toolbar-menu-item');
        if (firstItem) {
            firstItem.focus();
        }
    }

    function setLlmSectionOpenState(containerId, open) {
        const container = document.getElementById(containerId);
        if (!container) {
            return;
        }

        container.querySelectorAll('details.llm-collapsible').forEach((entry) => {
            entry.open = open;
        });
    }

    // Wires the controls inside freshly loaded log cards.
    function initializeLogControls(scope) {
        const root = scope || document;

        root.querySelectorAll('.search-input').forEach((input) => {
            input.addEventListener('input', () => {
                const targetId = input.dataset.target || '';
                const containerId = targetId.replace('_container', '');
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.modal-search-input').forEach((input) => {
            input.addEventListener('input', () => {
                const targetId = input.dataset.target || '';
                const target = document.getElementById(targetId);
                if (!target) {
                    return;
                }
                applySearchToContainer(target, input.value || '');
            });
        });

        root.querySelectorAll('.level-filter').forEach((checkbox) => {
            checkbox.addEventListener('change', () => {
                const containerId = checkbox.dataset.container || '';
                if (!containerId) {
                    return;
                }
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.filter-btn').forEach((button) => {
            button.addEventListener('click', () => {
                const containerId = button.dataset.container || '';
                const action = button.dataset.action || '';
                if (!containerId) {
                    return;
                }
                document.querySelectorAll('.level-filter[data-container="' + containerId + '"]').forEach((checkbox) => {
                    checkbox.checked = action === 'all';
                });
                applyLevelFilters(containerId);
            });
        });

        root.querySelectorAll('.llm-section-btn').forEach((button) => {
            button.addEventListener('click', () => {
                const targetId = button.dataset.target || '';
                const action = button.dataset.detailsAction || '';
                if (!targetId) {
                    return;
                }

                setLlmSectionOpenState(targetId, action === 'open');
            });
        });

        root.querySelectorAll('.log-container[data-level-filter="1"]').forEach((container) => {
            const containerId = (container.id || '').replace('_container', '');
            if (containerId === '') {
                return;
            }
            updateLevelCounts(containerId);
            applyLevelFilters(containerId);
        });

        root.querySelectorAll('.expand-button').forEach((button) => {
            button.addEventListener('click', () => {
                const sourceId = button.getAttribute('data-source') || '';
                const modalId = button.getAttribute('data-modal') || '';
                if (!sourceId || !modalId) {
                    return;
                }

                const source = document.getElementById(sourceId);
                const modal = document.getElementById(modalId);
                const modalContent = document.getElementById(modalId + '_content');
                if (!source || !modal || !modalContent) {
                    return;
                }

                modalContent.innerHTML = '<div class="log-container">' + source.innerHTML + '</div>';
                modal.style.display = 'block';
                convertTimestampElements(modal);
            });
        });

        convertTimestampElements(root);
    }

    document.body.addEventListener('click', async (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const closeButton = target ? target.closest('.close-modal') : null;
        if (closeButton instanceof HTMLElement) {
            const modalId = closeButton.getAttribute('data-close-modal');
            const modal = modalId ? document.getElementById(modalId) : null;
            if (modal) {
                modal.style.display = 'none';
            }
            return;
        }

        const copyBtn = target ? target.closest('.copy-llm-btn') : null;
        if (!(copyBtn instanceof HTMLElement)) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();

        const llmBlock = copyBtn.closest('.llm-block');
        if (!(llmBlock instanceof HTMLElement)) {
            return;
        }

        const copyChunks = Array.from(llmBlock.querySelectorAll('.llm-copy-content'));
        let content = '';
        if (copyChunks.length > 0) {
            content = copyChunks
                .map((node) => String(node.textContent || ''))
                .join('\n')
                .replace(/\s+$/, '');
        } else {
            const contentNode = llmBlock.querySelector('.log-message .llm-content');
            content = contentNode ? String(contentNode.textContent || '').replace(/\s+$/, '') : '';
        }
        const copied = content !== '' ? await copyTextToClipboard(content) : false;

        copyBtn.classList.remove('copied', 'failed');
        copyBtn.classList.add(copied ? 'copied' : 'failed');
        copyBtn.setAttribute('title', copied ? 'Copied' : 'Copy failed');
        window.setTimeout(() => {
            copyBtn.classList.remove('copied', 'failed');
            copyBtn.setAttribute('title', 'Copy to clipboard');
        }, 1200);
    });

    window.addEventListener('click', (event) => {
        if (event.target && event.target.classList && event.target.classList.contains('log-modal')) {
            event.target.style.display = 'none';
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        document.querySelectorAll('.log-modal').forEach((modal) => {
            modal.style.display = 'none';
        });
        const openMenu = document.querySelector('[data-toolbar-menu].open');
        if (openMenu) {
            closeToolbarMenu(openMenu, true);
        }
    });

    document.querySelectorAll('.tab-refresh-button').forEach((refreshBtn) => {
        refreshBtn.addEventListener('click', () => {
            window.location.reload();
        });
    });

    document.querySelectorAll('.tab-download-button').forEach((downloadBtn) => {
        downloadBtn.addEventListener('click', () => {
            const panelId = downloadBtn.getAttribute('data-panel') || 'tab-' + PANEL_NAME;
            const prefix = downloadBtn.getAttribute('data-download-prefix') || PANEL_NAME;
            downloadPanelLogs(panelId, prefix);
        });
    });

    document.querySelectorAll('[data-toolbar-menu]').forEach((menu) => {
        const toggle = menu.querySelector('.toolbar-menu-toggle');
        const panel = menu.querySelector('.toolbar-menu-panel');
        if (!toggle || !panel) {
            return;
        }

        toggle.addEventListener('click', () => {
            if (menu.classList.contains('open')) {
                closeToolbarMenu(menu, false);
            } else {
                openToolbarMenu(menu);
            }
        });

        toggle.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                openToolbarMenu(menu);
            }
        });

        panel.addEventListener('keydown', (event) => {
            const items = Array.from(panel.querySelectorAll('.toolbar-menu-item'));
            if (items.length === 0) {
                return;
            }
            const current = items.indexOf(document.activeElement);
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                items[(current + 1 + items.length) % items.length].focus();
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                items[(current - 1 + items.length) % items.length].focus();
            } else if (event.key === 'Home') {
                event.preventDefault();
                items[0].focus();
            } else if (event.key === 'End') {
                event.preventDefault();
                items[items.length - 1].focus();
            } else if (event.key === 'Tab') {
                closeToolbarMenu(menu, false);
            }
        });

        panel.addEventListener('click', (event) => {
            if (event.target && event.target.closest('.toolbar-menu-item')) {
                closeToolbarMenu(menu, true);
            }
        });
    });

    document.addEventListener('click', (event) => {
        const openMenu = document.querySelector('[data-toolbar-menu].open');
        if (openMenu && !openMenu.contains(event.target)) {
            closeToolbarMenu(openMenu, false);
        }
    });

    document.querySelectorAll('.tab-timezone-button').forEach((timezoneBtn) => {
        timezoneBtn.addEventListener('click', () => {
            useLocalTime = !useLocalTime;
            setTimezoneMode(useLocalTime ? LOCAL_MODE : UTC_MODE);
            updateTimezoneToggleText();
            convertTimestampElements(document);
        });
    });

    updateTimezoneToggleText();
    const initialLoad = loadLogPanel();

    const loadingOverlay = document.getElementById('loadingOverlay');
    if (loadingOverlay) {
        Promise.resolve(initialLoad).finally(() => {
            window.setTimeout(() => {
                loadingOverlay.classList.remove('active');
            }, 180);
        });
    }
})();
