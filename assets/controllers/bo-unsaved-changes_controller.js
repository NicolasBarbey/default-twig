import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';

/**
 * Warns before leaving an edit screen through a navigation link while a watched
 * form holds unsaved changes. Without it, the prev/next chevrons silently drop
 * everything the user typed.
 *
 * Usage:
 *   <div data-controller="bo-unsaved-changes"
 *        data-bo-unsaved-changes-modal-value="#product-unsaved-changes-modal">
 *       <form data-bo-unsaved-changes-target="form">…</form>
 *       <a href="…" data-bo-unsaved-changes-target="link">next</a>
 *   </div>
 *
 * The modal drives the outcome through four actions: #save submits the dirty
 * form (the server brings the user back to the same screen), #leave follows the
 * link, #submitAnyway sends the form that was held back, and dismissing keeps editing.
 * A page sends one form only: with several changed forms the modal hides `saveButton` and
 * swaps `oneFormMessage` for `severalFormsMessage`. Submitting a form of the page while
 * another watched one holds changes is held back too: the modal then shows `submitMessage`,
 * `leaveButton` gives way to `submitButton`. In both cases `tabNames` names the tabs
 * concerned, read from the tab button of the pane each changed form sits in. A changed form
 * carries `data-bo-unsaved-changes-dirty`. With `warnOnUnload`, the browser also asks before
 * any other way of leaving the page.
 */
export default class extends Controller {
    static targets = [
        'form', 'link', 'saveButton', 'leaveButton', 'submitButton',
        'oneFormMessage', 'severalFormsMessage', 'submitMessage', 'tabNames',
    ];

    static values = {
        modal: { type: String, default: '' },
        warnOnUnload: { type: Boolean, default: false },
    };

    initialize() {
        // The form targets connect before connect() runs.
        this.dirtyForms = new Set();
        this.pendingUrl = null;
        this.pendingSubmission = null;
        this.onFieldChange = (event) => this.fieldChanged(event);
        this.onOutsideFieldChange = (event) => this.outsideFieldChanged(event);
        this.onSubmit = (event) => this.submitted(event);
        this.onReset = (event) => this.markClean(event.currentTarget);
        this.onLinkClick = (event) => this.guard(event);
        this.onBeforeUnload = (event) => this.beforeUnload(event);
    }

    connect() {
        this.linkTargets.forEach((link) => link.addEventListener('click', this.onLinkClick));
        if (this.warnOnUnloadValue) {
            window.addEventListener('beforeunload', this.onBeforeUnload);
        }
        // Heard once the submit has gone through the listeners of the form, which may hold it back.
        document.addEventListener('submit', this.onSubmit);
        // A field outside its form (form="…") does not bubble through it.
        this.element.addEventListener('input', this.onOutsideFieldChange);
        this.element.addEventListener('change', this.onOutsideFieldChange);
    }

    disconnect() {
        this.linkTargets.forEach((link) => link.removeEventListener('click', this.onLinkClick));
        window.removeEventListener('beforeunload', this.onBeforeUnload);
        document.removeEventListener('submit', this.onSubmit);
        this.element.removeEventListener('input', this.onOutsideFieldChange);
        this.element.removeEventListener('change', this.onOutsideFieldChange);
    }

    formTargetConnected(form) {
        form.addEventListener('input', this.onFieldChange);
        form.addEventListener('change', this.onFieldChange);
        form.addEventListener('reset', this.onReset);
    }

    formTargetDisconnected(form) {
        form.removeEventListener('input', this.onFieldChange);
        form.removeEventListener('change', this.onFieldChange);
        form.removeEventListener('reset', this.onReset);
        this.markClean(form);
    }

    get dirty() {
        return this.dirtyForms.size > 0;
    }

    fieldChanged(event) {
        const form = event.currentTarget;
        // A field given to another form by its `form` attribute is not a change of this one.
        if ('form' in event.target && event.target.form !== form) {
            return;
        }
        this.markDirty(form);
    }

    outsideFieldChanged(event) {
        const form = 'form' in event.target ? event.target.form : null;
        if (form && this.formTargets.includes(form) && !form.contains(event.target)) {
            this.markDirty(form);
        }
    }

    markDirty(form) {
        this.dirtyForms.add(form);
        form.setAttribute('data-bo-unsaved-changes-dirty', '');
    }

    markClean(form) {
        this.dirtyForms.delete(form);
        form.removeAttribute('data-bo-unsaved-changes-dirty');
    }

    /** Read on the document, not in a microtask: the browser runs microtasks between two listeners of a click, before the one that holds the form back. */
    submitted(event) {
        const form = event.target;
        if (event.defaultPrevented) {
            return;
        }

        const lost = this.changedFormsLostBySubmitting(form);
        if (lost.length > 0 && this.modalElement) {
            event.preventDefault();
            this.pendingUrl = null;
            this.pendingSubmission = { form, submitter: event.submitter };
            this.offer(lost, true);

            return;
        }

        if (this.formTargets.includes(form)) {
            this.markClean(form);
        }
    }

    /** A form of this page that reloads it drops what the other watched forms hold. */
    changedFormsLostBySubmitting(form) {
        if (!this.element.contains(form) || form.target === '_blank' || form.method === 'dialog') {
            return [];
        }

        return Array.from(this.dirtyForms).filter((dirtyForm) => dirtyForm !== form);
    }

    beforeUnload(event) {
        if (!this.dirty) {
            return;
        }

        event.preventDefault();
        // Older browsers ask only when a return value is set.
        event.returnValue = '';
    }

    guard(event) {
        if (!this.dirty) {
            return;
        }

        const url = event.currentTarget.getAttribute('href');
        if (!url || !this.modalElement) {
            return;
        }

        event.preventDefault();
        this.pendingUrl = url;
        this.pendingSubmission = null;
        this.offer(Array.from(this.dirtyForms), false);
    }

    offer(changedForms, submitting) {
        const several = changedForms.length > 1;
        this.saveButtonTargets.forEach((button) => { button.hidden = submitting || several; });
        this.leaveButtonTargets.forEach((button) => { button.hidden = submitting; });
        this.submitButtonTargets.forEach((button) => { button.hidden = !submitting; });
        this.oneFormMessageTargets.forEach((message) => { message.hidden = submitting || several; });
        this.severalFormsMessageTargets.forEach((message) => { message.hidden = submitting || !several; });
        this.submitMessageTargets.forEach((message) => { message.hidden = !submitting; });

        const names = [...new Set(changedForms.map((form) => this.tabName(form)).filter(Boolean))].join(', ');
        this.tabNamesTargets.forEach((target) => {
            target.textContent = names;
            target.hidden = names === '';
        });

        const modalEl = this.modalElement;
        // A form sent from a dialog of the page: that dialog gives way, two do not stack.
        document.querySelectorAll('.modal.show').forEach((open) => {
            if (open !== modalEl) {
                Modal.getInstance(open)?.hide();
            }
        });
        (Modal.getInstance(modalEl) ?? new Modal(modalEl)).show();
    }

    /** The label of the tab the form is on, without its counter; nested panes answer for their outer tab. */
    tabName(form) {
        let pane = null;
        for (let found = form.closest('.tab-pane'); found && this.element.contains(found); found = found.parentElement.closest('.tab-pane')) {
            pane = found;
        }

        const tab = pane ? this.element.querySelector(`[data-bs-target="#${CSS.escape(pane.id)}"]`) : null;
        if (!tab) {
            return null;
        }

        const label = tab.cloneNode(true);
        label.querySelectorAll('.badge').forEach((badge) => badge.remove());

        return label.textContent.trim();
    }

    /** Sends the form that was held back, dropping the changes of the others. */
    submitAnyway() {
        const submission = this.pendingSubmission;
        this.pendingSubmission = null;
        this.hideModal();

        if (!submission) {
            return;
        }

        Array.from(this.dirtyForms).forEach((form) => this.markClean(form));
        submission.form.requestSubmit(submission.submitter);
    }

    /** Saves the dirty form; the server redirect decides where the user lands. */
    save() {
        if (this.dirtyForms.size > 1) {
            // Sending one would reload the page and drop the others.
            return;
        }
        const form = this.dirtyForm;
        if (!form) {
            this.leave();

            return;
        }

        this.hideModal();
        form.requestSubmit();
    }

    /** Follows the link that was intercepted, dropping the pending changes. */
    leave() {
        const url = this.pendingUrl;
        Array.from(this.dirtyForms).forEach((form) => this.markClean(form));
        this.pendingUrl = null;
        this.hideModal();

        if (url) {
            window.location.assign(url);
        }
    }

    /** The form last changed: a page may watch several (the product sheet and its combinations). */
    get dirtyForm() {
        return this.formTargets.find((form) => this.dirtyForms.has(form)) ?? null;
    }

    get modalElement() {
        return this.modalValue ? document.querySelector(this.modalValue) : null;
    }

    hideModal() {
        const modalEl = this.modalElement;
        if (modalEl) {
            Modal.getInstance(modalEl)?.hide();
        }
    }
}
