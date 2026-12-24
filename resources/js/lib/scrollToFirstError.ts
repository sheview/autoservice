import { nextTick } from 'vue';

const FIELD = 'input:not([type="hidden"]):not([type="file"]):not([disabled]), select:not([disabled]), textarea:not([disabled])';

/**
 * After the server refused a form: go to the first message on the page (InputError, in page order)
 * and put the cursor in its field, so nobody has to look for what is missing.
 */
export const scrollToFirstError = async (): Promise<void> => {
    await nextTick();
    const error = [...document.querySelectorAll<HTMLElement>('[data-input-error]')].find(
        (element) => element.offsetParent !== null && element.textContent?.trim(),
    );
    if (!error) return;

    const box = error.parentElement;
    const field = box?.querySelector<HTMLElement>(FIELD);
    // The field with its label; a big group of fields only by its message.
    (box && box.offsetHeight < window.innerHeight ? box : error).scrollIntoView({ behavior: 'smooth', block: 'center' });
    field?.focus({ preventScroll: true });
};
