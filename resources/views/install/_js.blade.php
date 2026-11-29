<div id="install-dialog-mask" class="install-dialog-mask" aria-hidden="true">
    <div class="install-dialog">
        <div class="install-dialog-header">{{ __('ptadmin::install.stream.processing') }}</div>
        <div id="install-console" class="install-console"></div>
        <div id="install-dialog-actions" class="install-dialog-actions" style="display: none;"></div>
    </div>
</div>
<script>
    (function () {
        const url = @json(route('ptadmin.install.stream', [], false));
        const formContainer = document.getElementById('install-forms');
        const submitButton = document.getElementById('submit');
        const formAlert = document.getElementById('install-form-alert');
        const dialogMask = document.getElementById('install-dialog-mask');
        const consoleBox = document.getElementById('install-console');
        const dialogActions = document.getElementById('install-dialog-actions');
        const i18n = {
            requiredIncomplete: @json(__('ptadmin::install.validation.required_incomplete')),
            requestSent: @json(__('ptadmin::install.stream.request_sent')),
            completed: @json(__('ptadmin::install.stream.completed')),
            close: @json(__('ptadmin::install.stream.close')),
            home: @json(__('ptadmin::install.stream.home')),
            admin: @json(__('ptadmin::install.stream.admin')),
            requestFailed: @json(__('ptadmin::install.stream.request_failed', ['status' => '__STATUS__'])),
            streamUnsupported: @json(__('ptadmin::install.stream.stream_unsupported')),
            sendFailed: @json(__('ptadmin::install.stream.send_failed')),
            timeout: @json(__('ptadmin::install.stream.timeout')),
            upstreamFailed: @json(__('ptadmin::install.stream.upstream_failed')),
            unexpectedResponse: @json(__('ptadmin::install.stream.unexpected_response')),
            interrupted: @json(__('ptadmin::install.stream.interrupted')),
            expired: @json(__('ptadmin::install.stream.expired')),
            uncertain: @json(__('ptadmin::install.stream.uncertain')),
            lastStage: @json(__('ptadmin::install.stream.last_stage', ['stage' => '__STAGE__'])),
            requestId: @json(__('ptadmin::install.stream.request_id', ['id' => '__ID__']))
        };

        if (!formContainer || !submitButton || !dialogMask || !consoleBox || !dialogActions) {
            return;
        }

        const stateMap = {
            error: 'error',
            success: 'success',
            process: 'process',
            info: 'info'
        };

        const eventAction = {
            state: 0,
            sendData: null,
            adminUrl: '',
            lastStage: '',
            reset: function () {
                this.state = 0;
                this.sendData = null;
                this.adminUrl = '';
                this.lastStage = '';
                consoleBox.innerHTML = '';
                dialogActions.innerHTML = '';
                dialogActions.style.display = 'none';
                dialogMask.classList.remove('is-visible');
                dialogMask.setAttribute('aria-hidden', 'true');
                updateSubmitState();
            },
            open: function () {
                dialogMask.classList.add('is-visible');
                dialogMask.setAttribute('aria-hidden', 'false');
                submitButton.disabled = true;
                submitButton.classList.add('is-disabled');
            },
            append: function (type, message) {
                const row = document.createElement('div');
                row.className = 'install-console-item';
                const badge = document.createElement('span');
                badge.className = 'install-console-badge ' + (stateMap[type] || 'info');
                badge.textContent = type;
                const content = document.createElement('div');
                content.textContent = message;
                row.appendChild(badge);
                row.appendChild(content);
                consoleBox.appendChild(row);
                consoleBox.scrollTop = consoleBox.scrollHeight;
                return row;
            },
            process: function (payload) {
                const data = payload;
                if (data.type === 'process') {
                    this.lastStage = data.message;
                }

                if (data.type === 'error') {
                    this.state = 2;
                }
                if (data.type === 'success') {
                    this.adminUrl = data.data && data.data.admin_url ? data.data.admin_url : '';
                }

                this.append(data.type || 'info', data.message || '');
            },
            fail: function () {
                this.renderActions(false);
            },
            success: function () {
                const row = this.append('success', i18n.completed);
                this.renderActions(true);

                let timer = 8;
                const timerNode = document.createElement('strong');
                timerNode.style.marginLeft = '6px';
                timerNode.textContent = String(timer);
                row.querySelector('div').appendChild(timerNode);

                const countdown = window.setInterval(function () {
                    timer -= 1;
                    timerNode.textContent = String(timer);
                    if (timer <= 0) {
                        window.clearInterval(countdown);
                        if (eventAction.adminUrl) {
                            window.location.href = eventAction.adminUrl;
                        }
                    }
                }, 1000);
            },
            renderActions: function (isSuccess) {
                dialogActions.style.display = 'flex';
                dialogActions.innerHTML = '';

                const closeButton = document.createElement('button');
                closeButton.type = 'button';
                closeButton.className = 'install-button install-button-secondary';
                closeButton.textContent = isSuccess ? i18n.home : i18n.close;
                closeButton.addEventListener('click', this.reset.bind(this));
                dialogActions.appendChild(closeButton);

                if (!isSuccess) {
                    return;
                }

                const adminButton = document.createElement('button');
                adminButton.type = 'button';
                adminButton.className = 'install-button install-button-primary';
                adminButton.textContent = i18n.admin;
                adminButton.addEventListener('click', function () {
                    if (eventAction.adminUrl) {
                        window.location.href = eventAction.adminUrl;
                    }
                });
                dialogActions.appendChild(adminButton);
            }
        };

        const forms = Array.from(formContainer.querySelectorAll('form'));
        // 代理终止 TLS 时，以浏览器实际访问地址填写站点 URL。
        formContainer.querySelector('[name="app_url"]').value = window.location.origin + @json(request()->getBaseUrl());
        const formFields = Array.prototype.slice.call(formContainer.querySelectorAll('input, select'));
        const driverField = formContainer.querySelector('[name="db_connection"]');
        const databaseField = formContainer.querySelector('[name="db_database"]');
        const serverDatabaseFields = Array.prototype.slice.call(formContainer.querySelectorAll('[data-server-database-only]'));
        const portField = formContainer.querySelector('[name="db_port"]');
        const driverPorts = {};
        let previousDriver = driverField ? driverField.value : '';
        let automaticDatabaseValue = databaseField ? databaseField.value : '';

        function syncDatabaseFields() {
            const isServerDatabase = driverField && ['mysql', 'pgsql'].includes(driverField.value);
            if (portField && driverField) {
                driverPorts[previousDriver] = portField.value;
                const option = driverField.selectedOptions[0];
                portField.value = driverPorts[driverField.value] || (option ? option.dataset.port : '');
                previousDriver = driverField.value;
            }
            serverDatabaseFields.forEach(function (wrapper) {
                wrapper.style.display = isServerDatabase ? '' : 'none';
                const field = wrapper.querySelector('input, select');
                if (field) {
                    field.disabled = !isServerDatabase;
                    field.required = isServerDatabase && field.name !== 'db_password';
                }
            });
            if (databaseField && databaseField.value === automaticDatabaseValue) {
                automaticDatabaseValue = isServerDatabase ? 'ptadmin' : 'ptadmin.db';
                databaseField.value = automaticDatabaseValue;
            }
        }

        function getEmptyRequiredFields() {
            return formFields.filter(function (field) {
                if (!field.required || field.disabled) {
                    return false;
                }
                return String(field.value || '').trim() === '';
            });
        }

        function updateSubmitState() {
            const hasEmptyRequired = getEmptyRequiredFields().length > 0;
            submitButton.disabled = hasEmptyRequired;
            submitButton.classList.toggle('is-disabled', hasEmptyRequired);
            return !hasEmptyRequired;
        }

        function clearFieldError(field) {
            const wrapper = field.closest('.install-field');
            if (wrapper) {
                wrapper.classList.remove('is-invalid');
            }
        }

        function showRequiredAlert(fields) {
            fields.forEach(function (field) {
                const wrapper = field.closest('.install-field');
                if (wrapper) {
                    wrapper.classList.add('is-invalid');
                }
            });

            if (formAlert) {
                formAlert.textContent = i18n.requiredIncomplete;
                formAlert.style.display = 'block';
            }

            if (fields[0]) {
                fields[0].focus();
            }
        }

        formFields.forEach(function (field) {
            field.addEventListener('input', function () {
                clearFieldError(field);
                if (formAlert && getEmptyRequiredFields().length === 0) {
                    formAlert.style.display = 'none';
                }
                updateSubmitState();
            });
            field.addEventListener('change', function () {
                clearFieldError(field);
                if (formAlert && getEmptyRequiredFields().length === 0) {
                    formAlert.style.display = 'none';
                }
                updateSubmitState();
            });
        });

        if (driverField) {
            driverField.addEventListener('change', function () {
                syncDatabaseFields();
                updateSubmitState();
            });
        }

        syncDatabaseFields();
        updateSubmitState();

        function submitInstallation(event) {
            event.preventDefault();
            if (eventAction.state === 1) {
                return;
            }
            const emptyFields = getEmptyRequiredFields();
            if (emptyFields.length > 0) {
                showRequiredAlert(emptyFields);
                updateSubmitState();
                return;
            }

            if (!forms.every(function (form) { return form.reportValidity(); })) {
                return;
            }

            eventAction.reset();
            eventAction.open();
            eventAction.state = 1;
            eventAction.sendData = new FormData();
            forms.forEach(function (form) {
                new FormData(form).forEach(function (value, key) {
                    eventAction.sendData.append(key, value);
                });
            });
            eventAction.process({type: 'info', message: i18n.requestSent});
            eventAction.send(eventAction.sendData);
        }

        submitButton.addEventListener('click', submitInstallation);
        forms.forEach(function (form) {
            form.addEventListener('submit', submitInstallation);
        });

        eventAction.send = function (formData) {
            if (window.fetch && window.ReadableStream) {
                fetchStream(formData);
                return;
            }

            xhrStream(formData);
        };

        function responseFailure(status, contentType, redirected) {
            if (status === 408 || status === 504) {
                return i18n.timeout + ' (HTTP ' + status + ')';
            }
            if (status === 502 || status === 503) {
                return i18n.upstreamFailed + ' (HTTP ' + status + ')';
            }
            if (status === 419) {
                return i18n.expired;
            }
            if (status < 200 || status >= 300) {
                return i18n.requestFailed.replace('__STATUS__', String(status));
            }
            if (redirected || !/^application\/x-ndjson(?:\s*;|$)/i.test(contentType || '')) {
                return i18n.unexpectedResponse;
            }
            return '';
        }

        // Fetch 与 XHR 共用终态和逐行解析，首个错误后不再消费错误页。
        function createStreamSession() {
            let buffer = '';
            let finished = false;
            let requestId = '';
            return {
                get finished() { return finished; },
                response: function (status, contentType, redirected, id) {
                    requestId = id || '';
                    const message = responseFailure(status, contentType, redirected);
                    if (message) {
                        this.fail(message);
                    }
                    return !finished;
                },
                consume: function (chunk, end = false) {
                    if (finished) {
                        return;
                    }
                    buffer += chunk;
                    let newline;
                    while (!finished && (newline = buffer.indexOf('\n')) !== -1) {
                        const line = buffer.slice(0, newline).trim();
                        buffer = buffer.slice(newline + 1);
                        this.event(line);
                    }
                    if (!finished && end) {
                        this.event(buffer.trim());
                        buffer = '';
                        if (!finished) {
                            this.fail(i18n.interrupted);
                        }
                    } else if (!finished && (buffer.trimStart().startsWith('<') || buffer.length > 262144)) {
                        this.fail(i18n.unexpectedResponse);
                    }
                },
                event: function (line) {
                    if (line === '' || finished) {
                        return;
                    }
                    let payload;
                    try {
                        payload = JSON.parse(line);
                    } catch (_) {
                        this.fail(i18n.unexpectedResponse);
                        return;
                    }
                    if (!payload || Array.isArray(payload) || typeof payload.type !== 'string' || typeof payload.message !== 'string') {
                        this.fail(i18n.unexpectedResponse);
                        return;
                    }
                    eventAction.process(payload);
                    if (payload.type === 'error' || payload.type === 'success') {
                        finished = true;
                        if (payload.type === 'success') {
                            eventAction.success();
                        } else {
                            eventAction.fail();
                        }
                    }
                },
                fail: function (message) {
                    if (finished) {
                        return;
                    }
                    finished = true;
                    buffer = '';
                    let detail = message + ' ' + i18n.uncertain;
                    if (eventAction.lastStage) {
                        detail += ' ' + i18n.lastStage.replace('__STAGE__', eventAction.lastStage);
                    }
                    if (requestId) {
                        detail += ' ' + i18n.requestId.replace('__ID__', requestId);
                    }
                    eventAction.process({type: 'error', message: detail});
                    eventAction.fail();
                }
            };
        }

        async function fetchStream(formData) {
            const stream = createStreamSession();
            let reader;
            try {
                const response = await fetch(url, {method: 'POST', body: formData, headers: {Accept: 'application/x-ndjson'}});
                if (!stream.response(response.status, response.headers.get('Content-Type'), response.redirected, response.headers.get('X-Request-ID'))) {
                    if (response.body) {
                        await response.body.cancel();
                    }
                    return;
                }
                if (!response.body) {
                    stream.fail(i18n.streamUnsupported);
                    return;
                }
                reader = response.body.getReader();
                const decoder = new TextDecoder();
                while (!stream.finished) {
                    const result = await reader.read();
                    stream.consume(result.done ? decoder.decode() : decoder.decode(result.value, {stream: true}), result.done);
                }
            } catch (_) {
                stream.fail(i18n.sendFailed);
            } finally {
                if (reader) {
                    try { await reader.cancel(); } catch (_) { /* 网络断开后取消可能失败，终态已记录。 */ }
                    reader.releaseLock();
                }
            }
        }

        function xhrStream(formData) {
            const xhr = new XMLHttpRequest();
            const stream = createStreamSession();
            let lastProcessedIndex = 0;
            let checked = false;

            function consume(end) {
                if (stream.finished) {
                    return;
                }
                if (!checked) {
                    checked = true;
                    const redirected = !!xhr.responseURL && xhr.responseURL !== new URL(url, window.location.href).href;
                    if (!stream.response(xhr.status, xhr.getResponseHeader('Content-Type'), redirected, xhr.getResponseHeader('X-Request-ID'))) {
                        xhr.abort();
                        return;
                    }
                }
                const chunk = xhr.responseText.substring(lastProcessedIndex);
                lastProcessedIndex = xhr.responseText.length;
                stream.consume(chunk, end);
                if (stream.finished && !end) {
                    xhr.abort();
                }
            }

            xhr.onprogress = function () { consume(false); };
            xhr.onload = function () { consume(true); };
            xhr.onerror = function () { stream.fail(i18n.sendFailed); };
            xhr.ontimeout = function () { stream.fail(i18n.timeout); };
            xhr.onabort = function () { stream.fail(i18n.interrupted); };
            xhr.open('POST', url, true);
            xhr.setRequestHeader('Accept', 'application/x-ndjson');
            try {
                xhr.send(formData);
            } catch (_) {
                stream.fail(i18n.sendFailed);
            }
        }
    })();
</script>
