import './bootstrap';

import * as NumberUtils from './utils/number';
import * as FormValidation from './utils/form-validation';
import * as ExportUtils from './utils/export';
import * as ContactUtils from './utils/contact';
import * as DateUtils from './utils/date';

window.NumberUtils = NumberUtils;
window.FormValidation = FormValidation;
window.ExportUtils = ExportUtils;
window.ContactUtils = ContactUtils;
window.DateUtils = DateUtils;

// Row action menus (.action-menu__panel) are position:fixed so a table's scroll box can't clip them.
// Call right after opening: anchors the panel under its trigger, flips it above when there's more room
// there, and keeps it on screen (scrolling inside when it fits neither way)
window.placeMenu = (trigger, panel, tries = 5) => {
    // x-show reveals the panel on the next frame, and a hidden panel measures 0×0
    if (!panel.offsetWidth) {
        if (tries) requestAnimationFrame(() => placeMenu(trigger, panel, tries - 1));
        return;
    }
    const pad = 8, gap = 6, vw = window.innerWidth, vh = window.innerHeight;
    const t = trigger.getBoundingClientRect();
    panel.style.maxHeight = '';
    const { width, height } = panel.getBoundingClientRect();
    let top = t.bottom + gap;
    if (top + height > vh - pad && t.top > vh - t.bottom) {
        top = Math.max(pad, t.top - gap - height);
    }
    panel.style.top = top + 'px';
    panel.style.left = Math.max(pad, Math.min(t.right - width, vw - pad - width)) + 'px';
    panel.style.right = 'auto';
    panel.style.maxHeight = (vh - pad - top) + 'px';
};

// Field-level feedback for every form: drop stale marks when something is submitted,
// and mark the fields named in a 422 response
window.axios.interceptors.request.use((config) => {
    if (['post', 'put', 'patch', 'delete'].includes((config.method || '').toLowerCase())) {
        FormValidation.clearErrors();
    }
    return config;
});

window.axios.interceptors.response.use((response) => response, (error) => {
    if (error.response?.status === 422 && error.response.data?.errors) {
        FormValidation.showServerErrors(error.response.data.errors);
    }
    return Promise.reject(error);
});

// Tab bars scroll sideways on phones; keep the active tab in view (no-op when every tab fits)
const revealActiveTab = (bar) => {
    const active = bar.querySelector('.utab-active');
    if (!active || bar.scrollWidth <= bar.clientWidth) {
        return;
    }
    const offset = active.getBoundingClientRect().left - bar.getBoundingClientRect().left + bar.scrollLeft;
    bar.scrollLeft = offset - (bar.clientWidth - active.offsetWidth) / 2;
};
document.addEventListener('alpine:initialized', () => document.querySelectorAll('.utab').forEach(revealActiveTab));
document.addEventListener('click', (event) => {
    const bar = event.target.closest('.utab');
    if (bar) {
        requestAnimationFrame(() => revealActiveTab(bar));
    }
});
