

'use strict';

/* =========================================================
   TOASTS
========================================================= */
window.Toast = {
    _container: null,

    _init() {
        if (!this._container) {
            this._container = document.querySelector('.toast-container');

            if (!this._container) {
                this._container = document.createElement('div');
                this._container.className = 'toast-container';
                document.body.appendChild(this._container);
            }
        }
    },

    show(message, type = 'info', duration = 4200) {
        this._init();

        const icons = {
            success: 'check-circle',
            danger: 'times-circle',
            error: 'times-circle',
            warning: 'exclamation-triangle',
            info: 'info-circle'
        };

        const cleanType = type === 'error' ? 'danger' : type;

        const toast = document.createElement('div');
        toast.className = `toast t-${cleanType}`;
        toast.innerHTML = `
            <span class="toast-ico">
                <i class="fas fa-${icons[type] || icons.info}"></i>
            </span>
            <span class="toast-msg">${escapeHtml(message)}</span>
        `;

        this._container.appendChild(toast);

        setTimeout(() => {
            toast.remove();
        }, duration);
    },

    success(message) {
        this.show(message, 'success');
    },

    error(message) {
        this.show(message, 'danger');
    },

    danger(message) {
        this.show(message, 'danger');
    },

    warn(message) {
        this.show(message, 'warning');
    },

    warning(message) {
        this.show(message, 'warning');
    },

    info(message) {
        this.show(message, 'info');
    }
};

/* =========================================================
   CUSTOM MODALS - NO BOOTSTRAP REQUIRED
========================================================= */
window.Modal = {
    _stack: [],

    _create(id, options = {}) {
        let modal = document.getElementById(id);

        if (!modal) {
            modal = document.createElement('div');
            modal.id = id;
            modal.className = 'modal-overlay';

            modal.innerHTML = `
                <div class="modal-box ${options.size || 'lg'}">
                    <div class="modal-header">
                        <div class="modal-title">
                            <div class="modal-ico">
                                <i class="fas fa-${options.icon || 'circle'}"></i>
                            </div>
                            <span class="modal-title-text">${escapeHtml(options.title || 'Details')}</span>
                        </div>

                        <button type="button" class="modal-close" data-modal-close="${id}">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>

                    <div class="modal-body" id="${id}-body">
                        ${loaderHtml()}
                    </div>

                    ${options.footer === false ? '' : `<div class="modal-footer" id="${id}-footer"></div>`}
                </div>
            `;

            document.body.appendChild(modal);

            modal.addEventListener('click', function (event) {
                if (event.target === modal) {
                    Modal.close(id);
                }
            });

            const closeBtn = modal.querySelector('[data-modal-close]');

            if (closeBtn) {
                closeBtn.addEventListener('click', function () {
                    Modal.close(id);
                });
            }
        }

        return modal;
    },

    open(id, options = {}) {
        const modal = this._create(id, options);

        const title = modal.querySelector('.modal-title-text');
        const icon = modal.querySelector('.modal-ico i');

        if (title && options.title) {
            title.textContent = options.title;
        }

        if (icon && options.icon) {
            icon.className = `fas fa-${options.icon}`;
        }

        document.body.style.overflow = 'hidden';

        requestAnimationFrame(() => {
            modal.classList.add('open');
        });

        if (!this._stack.includes(id)) {
            this._stack.push(id);
        }

        return modal;
    },

    close(id) {
        const modal = document.getElementById(id);

        if (!modal) return;

        modal.classList.remove('open');

        this._stack = this._stack.filter(item => item !== id);

        if (this._stack.length === 0) {
            document.body.style.overflow = '';
        }
    },

    closeAll() {
        [...this._stack].forEach(id => this.close(id));
    },

    setBody(id, html) {
        const body = document.getElementById(`${id}-body`);

        if (body) {
            body.innerHTML = html;
        }
    },

    setFooter(id, html) {
        const footer = document.getElementById(`${id}-footer`);

        if (footer) {
            footer.innerHTML = html;
        }
    },

    loading(id) {
        this.setBody(id, loaderHtml());
    }
};

/* =========================================================
   AJAX HELPERS
========================================================= */
window.Ajax = {
    async get(url) {
        const response = await fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'text/html, application/xhtml+xml'
            }
        });

        const text = await response.text();

        if (!response.ok) {
            throw new Error(text || `HTTP ${response.status}`);
        }

        return text;
    },

    async post(url, data = {}) {
        const isFormData = data instanceof FormData;

        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            body: isFormData ? data : new URLSearchParams(data),
            headers: isFormData
                ? {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
                : {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
        });

        const text = await response.text();

        let json;

        try {
            json = JSON.parse(text);
        } catch (error) {
            json = {
                success: response.ok,
                message: text
            };
        }

        if (!response.ok) {
            throw new Error(json.message || text || `HTTP ${response.status}`);
        }

        return json;
    }
};

/* =========================================================
   CLIENT MODALS
========================================================= */
window.viewClient = async function (id) {
    const modalId = 'm-view-client';

    Modal.open(modalId, {
        title: 'Client Profile',
        icon: 'user',
        size: 'lg'
    });

    Modal.loading(modalId);

    try {
        const html = await Ajax.get(
            `view_client.php?user_id=${encodeURIComponent(id)}&modal=1&ajax=1`
        );

        Modal.setBody(modalId, normalizeModalHtml(html));
        bindAjaxForms(modalId);

    } catch (error) {
        console.error(error);
        Modal.setBody(modalId, errorHtml(error.message || 'Failed to load client profile.'));
    }
};

window.editClientModal = async function (id) {
    const modalId = 'm-edit-client';

    Modal.open(modalId, {
        title: 'Edit Client',
        icon: 'user-edit',
        size: 'lg'
    });

    Modal.loading(modalId);

    try {
        const html = await Ajax.get(
            `view_client.php?user_id=${encodeURIComponent(id)}&modal=1&ajax=1&tab=edit`
        );

        Modal.setBody(modalId, normalizeModalHtml(html));
        bindAjaxForms(modalId);

    } catch (error) {
        console.error(error);
        Modal.setBody(modalId, errorHtml(error.message || 'Failed to load edit form.'));
    }
};

window.clientLoanDetails = async function (id) {
    const modalId = 'm-client-loans';

    Modal.open(modalId, {
        title: 'Client Loan Details',
        icon: 'file-invoice-dollar',
        size: 'lg'
    });

    Modal.loading(modalId);

    try {
        const html = await Ajax.get(
            `client_loan_details.php?client_id=${encodeURIComponent(id)}&modal=1&ajax=1`
        );

        Modal.setBody(modalId, normalizeModalHtml(html));
        bindAjaxForms(modalId);

    } catch (error) {
        console.error(error);
        Modal.setBody(modalId, errorHtml(error.message || 'Failed to load loan details.'));
    }
};

window.deleteClient = async function (id) {
    if (!(await Popup.confirm('Are you sure you want to delete this client?'))) {
        return;
    }

    try {
        const data = await Ajax.post('delete_client.php', {
            client_id: id
        });

        if (!data.success) {
            throw new Error(data.message || 'Delete failed.');
        }

        const row = document.getElementById(`client-row-${id}`);

        if (row) {
            row.style.opacity = '.35';

            setTimeout(() => {
                row.remove();
            }, 250);
        }

        Toast.success(data.message || 'Client deleted successfully.');

    } catch (error) {
        console.error(error);
        Toast.error(error.message || 'Delete request failed.');
    }
};

/* =========================================================
   LOAN MODALS
========================================================= */
window.viewLoan = async function (id) {
    const modalId = 'm-view-loan';

    Modal.open(modalId, {
        title: `Loan #${id}`,
        icon: 'file-invoice-dollar',
        size: 'lg'
    });

    Modal.loading(modalId);

    try {
        const html = await Ajax.get(`ajax/view_loan.php?id=${encodeURIComponent(id)}`);
        Modal.setBody(modalId, normalizeModalHtml(html));
        bindAjaxForms(modalId);

    } catch (error) {
        console.error(error);
        Modal.setBody(modalId, errorHtml('Failed to load loan details.'));
    }
};

/**
 * New loan form. type ('customer', 'member', 'startup', 'organisation')
 * limits the borrower list to that kind of client; omit it to list everyone.
 */
window.addLoanModal = async function (type) {
    const modalId = 'm-add-loan';
    const titles = {
        customer: 'Issue New Loan - Customer',
        member: 'Issue New Loan - Staff / Member',
        startup: 'Issue New Loan - Startup',
        organisation: 'Issue New Loan - Organisation'
    };
    const kind = titles[type] ? type : '';

    Modal.open(modalId, {
        title: kind ? titles[kind] : 'Issue New Loan',
        icon: 'plus-circle',
        size: 'lg'
    });

    Modal.loading(modalId);

    try {
        const html = await Ajax.get('ajax/add_loan_form.php' + (kind ? '?type=' + encodeURIComponent(kind) : ''));
        Modal.setBody(modalId, normalizeModalHtml(html));
        document.querySelectorAll('#' + modalId + ' select[data-search-select]').forEach(searchSelect);
        bindAjaxForms(modalId);

    } catch (error) {
        console.error(error);
        Modal.setBody(modalId, errorHtml('Failed to load loan form.'));
    }
};

window.addPaymentModal = async function (loanId) {
    const modalId = 'm-add-payment';

    Modal.open(modalId, {
        title: `Add Payment - Loan #${loanId}`,
        icon: 'money-bill-wave',
        size: 'md'
    });

    Modal.loading(modalId);

    try {
        const html = await Ajax.get(`ajax/payment_form.php?loan_id=${encodeURIComponent(loanId)}`);
        Modal.setBody(modalId, normalizeModalHtml(html));
        bindAjaxForms(modalId);

    } catch (error) {
        console.error(error);
        Modal.setBody(modalId, errorHtml('Failed to load payment form.'));
    }
};

window.toggleClientStatus = async function (userId, current) {
    const action = Number(current) === 1 ? 'Block' : 'Activate';

    if (!(await Popup.confirm(`${action} this client?`))) {
        return;
    }

    try {
        const data = await Ajax.post('ajax/toggle_client.php', {
            user_id: userId,
            status: current
        });

        if (!data.success) {
            throw new Error(data.message || 'Action failed.');
        }

        Toast.success(data.message || `Client ${action.toLowerCase()}d successfully.`);

        setTimeout(() => {
            window.location.reload();
        }, 700);

    } catch (error) {
        console.error(error);
        Toast.error(error.message || 'Action failed.');
    }
};

/* =========================================================
   AJAX FORM BINDER
========================================================= */
function bindAjaxForms(modalId = '') {
    const scope = modalId
        ? document.getElementById(`${modalId}-body`)
        : document;

    if (!scope) return;

    const forms = scope.querySelectorAll('form.ajax-form, form[data-ajax="true"]');

    forms.forEach(form => {
        if (form.dataset.ajaxBound === '1') {
            return;
        }

        form.dataset.ajaxBound = '1';

        form.addEventListener('submit', async function (event) {
            event.preventDefault();

            const button = form.querySelector('[type="submit"]');
            const oldHtml = button ? button.innerHTML : '';

            try {
                if (button) {
                    button.disabled = true;
                    button.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Saving...';
                }

                const data = await Ajax.post(form.action, new FormData(form));

                if (!data.success) {
                    throw new Error(data.message || 'Save failed.');
                }

                Toast.success(data.message || 'Saved successfully.');

                setTimeout(() => {
                    window.location.reload();
                }, 700);

            } catch (error) {
                console.error(error);
                Toast.error(error.message || 'Request failed.');
                // Only after a failure: once saved, the button stays off until the
                // page reloads, so a second click cannot save twice.
                if (button) {
                    button.disabled = false;
                    button.innerHTML = oldHtml;
                }
            }
        });
    });
}

/* =========================================================
   LOAN VIEW PAGE INTERACTIONS
========================================================= */
window.LoanView = (() => {

    function injectTabFallbackCss() {
        if (document.getElementById('loan-view-tab-fallback-css')) {
            return;
        }

        const style = document.createElement('style');
        style.id = 'loan-view-tab-fallback-css';
        style.textContent = `
            .loan-view-page .tab-pane {
                display: none;
            }

            .loan-view-page .tab-pane.show.active,
            .loan-view-page .tab-pane.active {
                display: block;
            }
        `;

        document.head.appendChild(style);
    }

    function initTabs() {
        const tabKey = 'loanView_activeTab_' + window.location.pathname + window.location.search.replace(/([?&])export=pdf(&|$)/, '$1');

        const tabList =
            document.getElementById('loanTabs') ||
            document.querySelector('.loan-view-page .loan-tabs') ||
            document.querySelector('.loan-tabs');

        if (!tabList) return;

        injectTabFallbackCss();

        const tabButtons = Array.from(
            tabList.querySelectorAll('[data-bs-toggle="pill"], [data-bs-toggle="tab"], [data-tab-target]')
        );

        if (!tabButtons.length) return;

        const panes = Array.from(document.querySelectorAll('.loan-view-page .tab-pane'));

        function getTarget(button) {
            return (
                button.getAttribute('data-bs-target') ||
                button.getAttribute('data-target') ||
                button.getAttribute('href') ||
                button.getAttribute('data-tab-target') ||
                ''
            );
        }

        function showTab(button, save = true) {
            const target = getTarget(button);

            if (!target || target === '#') return;

            const pane = document.querySelector(target);

            if (!pane) return;

            tabButtons.forEach(btn => {
                btn.classList.remove('active');
                btn.setAttribute('aria-selected', 'false');
            });

            panes.forEach(item => {
                item.classList.remove('show', 'active');
                item.style.display = 'none';
            });

            button.classList.add('active');
            button.setAttribute('aria-selected', 'true');

            pane.classList.add('show', 'active');
            pane.style.display = 'block';

            if (save) {
                sessionStorage.setItem(tabKey, target);
            }

            if (target === '#payments' || target === '#payment-history-pane') {
                animateBalances();
            }
        }

        tabButtons.forEach(button => {
            if (button.dataset.loanTabBound === '1') {
                return;
            }

            button.dataset.loanTabBound = '1';

            button.addEventListener('click', function (event) {
                event.preventDefault();
                showTab(button, true);
            });
        });

        let savedTarget = sessionStorage.getItem(tabKey);

        let initialButton = null;

        if (savedTarget) {
            initialButton = tabButtons.find(btn => getTarget(btn) === savedTarget);
        }

        if (!initialButton) {
            initialButton =
                tabButtons.find(btn => btn.classList.contains('active')) ||
                tabButtons[0];
        }

        showTab(initialButton, false);
    }

    function initPaymentForm() {
        const form = document.getElementById('form-add-payment-inline');

        if (!form) return;

        const amountInput = form.querySelector('[name="amount"]');
        const maxBalance = parseFloat(form.dataset.balance || 0);
        const feedback = document.getElementById('payment-feedback');

        if (amountInput) {
            amountInput.addEventListener('input', () => {
                const value = parseFloat(amountInput.value) || 0;

                if (value > maxBalance) {
                    amountInput.value = maxBalance;
                }

                if (feedback) {
                    feedback.textContent = '';
                    feedback.style.display = 'none';
                }
            });
        }

        if (form.dataset.paymentBound === '1') {
            return;
        }

        form.dataset.paymentBound = '1';

        form.addEventListener('submit', async function (event) {
            event.preventDefault();

            if (feedback) {
                feedback.textContent = '';
                feedback.style.display = 'none';
            }

            const amountValue = parseFloat(amountInput ? amountInput.value : 0) || 0;

            if (amountValue <= 0) {
                if (feedback) {
                    feedback.textContent = 'Please enter a valid payment amount.';
                    feedback.style.display = 'block';
                }

                Toast.warn('Please enter a valid payment amount.');
                return;
            }

            if (maxBalance > 0 && amountValue > maxBalance) {
                if (feedback) {
                    feedback.textContent = 'Payment amount cannot exceed the outstanding balance.';
                    feedback.style.display = 'block';
                }

                Toast.warn('Payment amount cannot exceed the outstanding balance.');
                return;
            }

            const button = form.querySelector('[type="submit"]');
            const oldHtml = button ? button.innerHTML : '';

            try {
                if (button) {
                    button.disabled = true;
                    button.innerHTML = '<span class="lp-spinner"></span> Saving...';
                }

                const actionUrl = form.getAttribute('action') || 'added_payment.php';
                const data = await Ajax.post(actionUrl, new FormData(form));

                if (!data.success) {
                    throw new Error(data.message || 'Failed to save payment.');
                }

                Toast.success(data.message || 'Payment recorded successfully.');

                setTimeout(() => {
                    window.location.reload();
                }, 900);

            } catch (error) {
                console.error(error);

                Toast.error(error.message || 'Server error. Please try again.');

                if (feedback) {
                    feedback.textContent = error.message || 'An error occurred.';
                    feedback.className = 'lp-form-error';
                    feedback.style.display = 'block';
                }
            } finally {
                if (button) {
                    button.innerHTML = oldHtml;
                    button.disabled = false;
                }
            }
        });
    }

    function animateBalances() {
        document.querySelectorAll('[data-balance]').forEach(element => {
            if (element.dataset.animated === '1') {
                return;
            }

            element.dataset.animated = '1';

            const target = parseFloat(element.dataset.balance) || 0;
            const start = target * 1.08;
            const duration = 600;
            const startTime = performance.now();

            function tick(now) {
                const percent = Math.min((now - startTime) / duration, 1);
                const eased = 1 - Math.pow(1 - percent, 3);
                const current = start + (target - start) * eased;

                element.textContent = formatUGX(current);

                if (percent < 1) {
                    requestAnimationFrame(tick);
                } else {
                    element.textContent = formatUGX(target);
                }
            }

            requestAnimationFrame(tick);
        });
    }

    function initPdfExport() {
        const button = document.getElementById('btn-export-pdf');

        if (!button) return;

        if (button.dataset.pdfBound === '1') {
            return;
        }

        button.dataset.pdfBound = '1';

        button.addEventListener('click', function () {
            const oldHtml = button.innerHTML;

            button.innerHTML = '<span class="lp-spinner"></span> Generating...';
            button.classList.add('disabled');

            setTimeout(() => {
                button.innerHTML = oldHtml;
                button.classList.remove('disabled');
            }, 7000);
        });
    }

    function init() {
        initTabs();
        initPaymentForm();
        initPdfExport();
    }

    return {
        init,
        initTabs,
        animateBalances
    };
})();

/* =========================================================
   PAGE UTILITIES
========================================================= */
// The phone menu is handled by includes/portal_nav.php (window.portalNav).
window.toggleSidebar = function () {
    if (window.portalNav) {
        window.portalNav.toggle();
        return;
    }
    const sidebar = document.querySelector('.sidebar');
    if (sidebar) sidebar.classList.toggle('open');
};

window.toggleNotifications = function () {
    const panel = document.getElementById('notif-panel');

    if (!panel) return;

    panel.style.display = panel.style.display === 'block' ? 'none' : 'block';
};

window.download_table_as_csv = function (tableId, filename = 'export.csv') {
    const table = document.getElementById(tableId);

    if (!table) return;

    const csv = Array.from(table.querySelectorAll('tr'))
        .map(row => {
            return Array.from(row.querySelectorAll('th,td'))
                .map(cell => `"${cell.innerText.replace(/"/g, '""').trim()}"`)
                .join(',');
        })
        .join('\n');

    const link = document.createElement('a');
    link.href = 'data:text/csv;charset=utf-8,' + encodeURIComponent(csv);
    link.download = filename;
    link.click();
};

window.buildPagination = function (containerId, currentPage, totalPages, onPage) {
    const container = document.getElementById(containerId);

    if (!container) return;

    let html = '';

    html += `
        <button class="pg-btn ${currentPage <= 1 ? 'dis' : ''}" onclick="${onPage}(${currentPage - 1})">
            <i class="fas fa-chevron-left"></i>
        </button>
    `;

    for (let i = 1; i <= totalPages; i++) {
        if (
            totalPages > 7 &&
            i > 2 &&
            i < totalPages - 1 &&
            Math.abs(i - currentPage) > 1
        ) {
            if (i === 3 || i === totalPages - 2) {
                html += '<span class="pg-dots">...</span>';
            }
            continue;
        }

        html += `
            <button class="pg-btn ${i === currentPage ? 'act' : ''}" onclick="${onPage}(${i})">
                ${i}
            </button>
        `;
    }

    html += `
        <button class="pg-btn ${currentPage >= totalPages ? 'dis' : ''}" onclick="${onPage}(${currentPage + 1})">
            <i class="fas fa-chevron-right"></i>
        </button>
    `;

    container.innerHTML = html;
};

/* =========================================================
   GLOBAL EVENTS
========================================================= */
document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        Modal.closeAll();
    }
});

document.addEventListener('click', function (event) {
    document.querySelectorAll('.dropdown.open').forEach(dropdown => {
        if (!dropdown.contains(event.target)) {
            dropdown.classList.remove('open');
        }
    });

    const dropdownTrigger = event.target.closest('[data-dd]');

    if (dropdownTrigger) {
        const dropdown = dropdownTrigger.closest('.dropdown');

        if (dropdown) {
            dropdown.classList.toggle('open');
        }
    }

    const notificationPanel = document.getElementById('notif-panel');

    if (
        notificationPanel &&
        notificationPanel.style.display === 'block' &&
        !notificationPanel.contains(event.target) &&
        !event.target.closest('[onclick*=toggleNotifications]')
    ) {
        notificationPanel.style.display = 'none';
    }

    const sidebar = document.querySelector('.sidebar');

    if (
        sidebar &&
        sidebar.classList.contains('open') &&
        !sidebar.contains(event.target) &&
        !event.target.closest('.hamburger')
    ) {
        sidebar.classList.remove('open');
    }
});

/* =========================================================
   INIT
========================================================= */
document.addEventListener('DOMContentLoaded', function () {
    if (window.LoanView) {
        LoanView.init();
    }

    bindAjaxForms();

    const currentPage = window.location.pathname.split('/').pop();

    document.querySelectorAll('.sidebar .nav-link, .main-nav .nav-link').forEach(link => {
        const href = link.getAttribute('href');

        if (href && href === currentPage) {
            link.classList.add('active');
        }
    });

    const flash = document.getElementById('_flash');

    if (flash) {
        const type = flash.dataset.type || 'info';
        const message = flash.textContent.trim();

        if (type === 'success') Toast.success(message);
        else if (type === 'error' || type === 'danger') Toast.error(message);
        else if (type === 'warning') Toast.warn(message);
        else Toast.info(message);

        flash.remove();
    }

    document.querySelectorAll('.js-view-client').forEach(button => {
        button.addEventListener('click', function () {
            viewClient(this.dataset.id);
        });
    });

    document.querySelectorAll('.js-edit-client').forEach(button => {
        button.addEventListener('click', function () {
            editClientModal(this.dataset.id);
        });
    });

    document.querySelectorAll('.js-loan-details').forEach(button => {
        button.addEventListener('click', function () {
            clientLoanDetails(this.dataset.id);
        });
    });

    document.querySelectorAll('.js-delete-client').forEach(button => {
        button.addEventListener('click', function () {
            deleteClient(this.dataset.id);
        });
    });
});

/* =========================================================
   HELPERS
========================================================= */
function loaderHtml() {
    return `
        <div class="ajax-loading">
            <div class="spinner"></div>
            <span>Loading...</span>
        </div>
    `;
}

function errorHtml(message) {
    return `
        <div class="alert alert-danger">
            <i class="fas fa-exclamation-circle"></i>
            <span>${escapeHtml(message)}</span>
        </div>
    `;
}

function normalizeModalHtml(html) {
    const raw = String(html || '').trim();

    if (!raw) {
        return `
            <div class="empty-state">
                <i class="fas fa-info-circle"></i>
                <h3>No content returned</h3>
            </div>
        `;
    }

    const parser = new DOMParser();
    const doc = parser.parseFromString(raw, 'text/html');

    const partial =
        doc.querySelector('[data-modal-content]') ||
        doc.querySelector('#modalContent') ||
        doc.querySelector('.modal-partial') ||
        doc.querySelector('.client-modal-partial');

    if (partial) {
        return partial.innerHTML;
    }

    const body = doc.body ? doc.body.innerHTML.trim() : '';

    return body || raw;
}

function formatUGX(amount) {
    return 'UGX ' + Math.round(amount).toLocaleString('en-UG');
}

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
/* =========================================================
   COLLAPSIBLE SIDEBAR GROUPS (accordion: one group open)
========================================================= */
document.addEventListener('click', function (event) {
    const toggle = event.target.closest('.nav-group-toggle');
    if (!toggle) return;

    const section = toggle.closest('.nav-section');
    const opening = !section.classList.contains('open');

    document.querySelectorAll('.nav-section').forEach(function (other) {
        const open = other === section ? opening : false;
        other.classList.toggle('open', open);
        const button = other.querySelector('.nav-group-toggle');
        if (button) button.setAttribute('aria-expanded', open ? 'true' : 'false');
        other.querySelectorAll('.nav-items a').forEach(function (link) {
            if (open) link.removeAttribute('tabindex');
            else link.setAttribute('tabindex', '-1');
        });
    });
});

/* =========================================================
   POPUPS: Popup.confirm() and Popup.alert() replace the browser's
   confirm()/alert() boxes on every admin page.
   - Buttons, links and forms written as onclick/onsubmit="return confirm('...')"
     are switched to the custom popup automatically.
   - window.alert() shows the custom popup.
   - Pages that alert() and then redirect (added_loan.php, status_client.php...)
     queue the message (admin/includes/alert_bridge.php); it shows here.
========================================================= */
window.Popup = (function () {
    let chain = Promise.resolve();

    const DANGER = /\b(delete|remove|block|reject|permanently|cannot be recovered|soft-delete|deactivate|discard)\b/i;
    const ERROR = /\b(fail|failed|invalid|not found|not authori[sz]ed|error|exceed|exceeded|cannot|denied|required|missing|unable|wrong)\b/i;
    const SUCCESS = /\b(success|successfully|saved|added|approved|updated|deleted|created|done|disbursed|recorded)\b/i;

    function build(kind, message, opts) {
        const tone = opts.tone || (kind === 'confirm'
            ? (DANGER.test(message) ? 'danger' : 'primary')
            : (ERROR.test(message) ? 'danger' : (SUCCESS.test(message) ? 'success' : 'primary')));
        const icon = {
            danger: kind === 'confirm' ? 'exclamation-triangle' : 'times-circle',
            success: 'check-circle',
            primary: kind === 'confirm' ? 'question-circle' : 'info-circle'
        }[tone];
        const title = opts.title || (kind === 'confirm'
            ? (tone === 'danger' ? 'Please confirm' : 'Are you sure?')
            : (tone === 'danger' ? 'Something went wrong' : (tone === 'success' ? 'Done' : 'Notice')));
        const okText = opts.okText || (kind === 'confirm' ? (tone === 'danger' ? 'Yes, continue' : 'Yes') : 'OK');

        const overlay = document.createElement('div');
        overlay.className = 'ns-pop-overlay';
        overlay.innerHTML =
            '<div class="ns-pop t-' + tone + '" role="' + (kind === 'confirm' ? 'alertdialog' : 'dialog') + '" aria-modal="true" aria-labelledby="nsPopTitle" aria-describedby="nsPopMsg">' +
                '<div class="ns-pop-ico"><i class="fas fa-' + icon + '"></i></div>' +
                '<div class="ns-pop-title" id="nsPopTitle">' + escapeHtml(title) + '</div>' +
                '<div class="ns-pop-msg" id="nsPopMsg">' + escapeHtml(message) + '</div>' +
                '<div class="ns-pop-actions">' +
                    (kind === 'confirm' ? '<button type="button" class="btn btn-secondary" data-ns="cancel">' + escapeHtml(opts.cancelText || 'Cancel') + '</button>' : '') +
                    '<button type="button" class="btn ' + (tone === 'danger' ? 'btn-danger' : 'btn-primary') + '" data-ns="ok">' + escapeHtml(okText) + '</button>' +
                '</div>' +
            '</div>';
        return overlay;
    }

    function open(kind, message, opts) {
        opts = opts || {};
        message = String(message == null ? '' : message);
        const run = function () {
            return new Promise(function (resolve) {
                const overlay = build(kind, message, opts);
                const before = document.activeElement;
                document.body.appendChild(overlay);
                requestAnimationFrame(function () { overlay.classList.add('open'); });
                const ok = overlay.querySelector('[data-ns="ok"]');
                const cancel = overlay.querySelector('[data-ns="cancel"]');
                ok.focus();

                function close(result) {
                    document.removeEventListener('keydown', onKey, true);
                    overlay.classList.remove('open');
                    setTimeout(function () { overlay.remove(); }, 160);
                    if (before && typeof before.focus === 'function') {
                        try { before.focus({ preventScroll: true }); } catch (e) { /* element gone */ }
                    }
                    resolve(result);
                }
                function onKey(e) {
                    if (e.key === 'Escape') {
                        e.preventDefault();
                        close(kind !== 'confirm');
                    } else if (e.key === 'Tab') {
                        // Keep focus inside the popup.
                        const items = [cancel, ok].filter(Boolean);
                        const i = items.indexOf(document.activeElement);
                        e.preventDefault();
                        items[(i + (e.shiftKey ? items.length - 1 : 1)) % items.length].focus();
                    }
                }
                document.addEventListener('keydown', onKey, true);
                ok.addEventListener('click', function () { close(true); });
                if (cancel) cancel.addEventListener('click', function () { close(false); });
                overlay.addEventListener('click', function (e) { if (e.target === overlay) close(kind !== 'confirm'); });
            });
        };
        // One popup at a time.
        const p = chain.then(run, run);
        chain = p.catch(function () {});
        return p;
    }

    return {
        confirm: function (message, opts) { return open('confirm', message, opts); },
        alert: function (message, opts) { return open('alert', message, opts); }
    };
})();

(function () {
    const nativeAlert = window.alert.bind(window);
    window.alert = function (message) {
        if (!document.body) { nativeAlert(message); return; }
        Popup.alert(message);
    };

    const INLINE = /^\s*return\s+(?:window\.)?confirm\(\s*(['"`])([\s\S]*)\1\s*\)\s*;?\s*$/;

    function unescapeJs(s) {
        return s.replace(/\\(['"`\\])/g, '$1').replace(/\\n/g, '\n');
    }

    /** onclick/onsubmit="return confirm('...')" becomes data-ns-confirm="..." */
    function upgrade(root) {
        if (!root || !root.querySelectorAll) return;
        const nodes = [];
        if (root.matches && root.matches('[onclick],[onsubmit]')) nodes.push(root);
        root.querySelectorAll('[onclick],[onsubmit]').forEach(function (n) { nodes.push(n); });
        nodes.forEach(function (el) {
            ['onclick', 'onsubmit'].forEach(function (attr) {
                const code = el.getAttribute(attr);
                const m = code && code.match(INLINE);
                if (m) {
                    el.removeAttribute(attr);
                    el.setAttribute('data-ns-confirm', unescapeJs(m[2]));
                }
            });
        });
    }

    // Buttons and links that need confirming.
    document.addEventListener('click', function (e) {
        const el = e.target.closest('[data-ns-confirm]');
        if (!el || el.tagName === 'FORM') return;
        if (el.dataset.nsOk === '1') { delete el.dataset.nsOk; return; }
        e.preventDefault();
        e.stopImmediatePropagation();
        Popup.confirm(el.getAttribute('data-ns-confirm')).then(function (ok) {
            if (!ok) return;
            if (el.tagName === 'A' && el.getAttribute('href')) {
                if (el.target === '_blank') window.open(el.href, '_blank', 'noopener');
                else window.location.href = el.href;
                return;
            }
            if (el.form && el.form.hasAttribute('data-ns-confirm')) el.form.dataset.nsOk = '1';
            el.dataset.nsOk = '1';
            el.click();
        });
    }, true);

    // Forms that need confirming.
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (!form.hasAttribute || !form.hasAttribute('data-ns-confirm')) return;
        if (form.dataset.nsOk === '1') { delete form.dataset.nsOk; return; }
        e.preventDefault();
        e.stopImmediatePropagation();
        const submitter = e.submitter && e.submitter.form === form ? e.submitter : null;
        Popup.confirm(form.getAttribute('data-ns-confirm')).then(function (ok) {
            if (!ok) return;
            form.dataset.nsOk = '1';
            if (typeof form.requestSubmit === 'function') {
                if (submitter) form.requestSubmit(submitter); else form.requestSubmit();
            } else {
                form.submit();
            }
        });
    }, true);

    function start() {
        upgrade(document.body);
        new MutationObserver(function (list) {
            list.forEach(function (m) { m.addedNodes.forEach(function (n) { upgrade(n); }); });
        }).observe(document.body, { childList: true, subtree: true });
        // Messages from a page that alerted and then redirected here.
        try {
            const queued = JSON.parse(sessionStorage.getItem('nsAlerts') || '[]');
            sessionStorage.removeItem('nsAlerts');
            queued.forEach(function (msg) { Popup.alert(msg); });
        } catch (err) { /* storage unavailable */ }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();

/*
 * A long <select data-search-select="placeholder"> becomes a search box with a
 * list of matches. The select stays in the form (hidden) and keeps its value and
 * change handler, so nothing else has to know.
 */
function searchSelect(select) {
    if (select.dataset.searchReady) return;
    select.dataset.searchReady = '1';

    const MAX = 50;
    const clean = (s) => s.replace(/\s+/g, ' ').trim();
    const norm = (s) => clean(s).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    // 0772..., 256772... and +256 772... are the same number.
    const phone = (s) => s.replace(/\D/g, '').replace(/^(256|0)/, '');

    const items = Array.from(select.options).filter((o) => o.value).map((o) => {
        const group = o.parentNode.tagName === 'OPTGROUP' ? o.parentNode.label : '';
        const [label, limit] = clean(o.textContent).split(/ (?=Limit: UGX)/);
        return { value: o.value, label, limit: limit || '', group, text: norm(label + ' ' + group), digits: label.replace(/\D/g, '') };
    });

    const box = document.createElement('div');
    box.className = 'search-select';
    const input = document.createElement('input');
    input.type = 'text';
    input.id = select.id + '_search';
    input.className = 'form-control';
    input.placeholder = select.dataset.searchSelect;
    input.autocomplete = 'off';
    input.required = select.required;
    const list = document.createElement('div');
    list.className = 'search-select-list';
    list.id = select.id + '_list';
    list.hidden = true;
    list.setAttribute('role', 'listbox');
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', list.id);
    input.setAttribute('aria-expanded', 'false');

    select.required = false;
    select.style.display = 'none';
    select.before(box);
    box.append(input, list);
    document.querySelectorAll('label[for="' + select.id + '"]').forEach((l) => { l.htmlFor = input.id; });

    let shown = [];
    let active = -1;

    function setValue(value) {
        if (select.value === value) return;
        select.value = value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function close() {
        list.hidden = true;
        active = -1;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
    }

    function choose(item) {
        input.value = item.label + (item.group ? ' · ' + item.group : '');
        setValue(item.value);
        close();
    }

    function highlight(i) {
        const rows = list.querySelectorAll('[role=option]');
        if (!rows.length) return;
        active = (i + rows.length) % rows.length;
        rows.forEach((r, n) => r.setAttribute('aria-selected', n === active ? 'true' : 'false'));
        rows[active].scrollIntoView({ block: 'nearest' });
        input.setAttribute('aria-activedescendant', rows[active].id);
    }

    function render(query) {
        const words = norm(query).split(' ').filter(Boolean);
        const number = /^[\d\s+()-]+$/.test(query) ? phone(query) : '';
        const found = items.filter((it) => words.every((w) => it.text.includes(w)) || (number !== '' && it.digits.includes(number)));
        shown = found.slice(0, MAX);
        list.textContent = '';
        let group = null;
        shown.forEach((it, i) => {
            if (it.group !== group) {
                group = it.group;
                const head = document.createElement('div');
                head.className = 'search-select-group';
                head.textContent = group;
                list.append(head);
            }
            const row = document.createElement('div');
            row.className = 'search-select-item';
            row.id = list.id + '_' + i;
            row.setAttribute('role', 'option');
            row.textContent = it.label;
            if (it.limit) {
                const small = document.createElement('small');
                small.textContent = it.limit;
                row.append(small);
            }
            row.addEventListener('click', () => choose(it));
            list.append(row);
        });
        if (found.length === 0 || found.length > MAX) {
            const note = document.createElement('div');
            note.className = 'search-select-note';
            note.textContent = found.length === 0
                ? 'No match. People who already have a pending or open loan are not listed.'
                : 'Showing ' + MAX + ' of ' + found.length + '. Type more to narrow the list.';
            list.append(note);
        }
        list.hidden = false;
        list.scrollTop = 0;
        active = -1;
        input.setAttribute('aria-expanded', 'true');
        input.removeAttribute('aria-activedescendant');
    }

    input.addEventListener('focus', () => {
        if (select.value) input.select(); else render(input.value);
    });
    input.addEventListener('click', () => { if (list.hidden) render(select.value ? '' : input.value); });
    // Changing the text drops the earlier choice, so a loan never goes to someone no longer shown.
    input.addEventListener('input', () => { setValue(''); render(input.value); });
    input.addEventListener('blur', () => { close(); if (!select.value) input.value = ''; });
    // Keep the box focused while the list is clicked or scrolled.
    list.addEventListener('mousedown', (e) => e.preventDefault());
    input.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (list.hidden) render(select.value ? '' : input.value);
            highlight(e.key === 'ArrowDown' ? active + 1 : (active < 0 ? -1 : active - 1));
        } else if (e.key === 'Enter' && !list.hidden) {
            e.preventDefault();
            if (active >= 0) choose(shown[active]);
            else if (shown.length === 1) choose(shown[0]);
        } else if (e.key === 'Escape' && !list.hidden) {
            e.preventDefault();
            e.stopPropagation(); // close the list, not the modal
            close();
        }
    });
}
