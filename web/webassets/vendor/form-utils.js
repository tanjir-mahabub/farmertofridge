/**
 * Form Utilities for Flatpickr and Awesomplete
 */

// Add Awesomplete CSS fixes
const awesompleteStyles = document.createElement('style');
awesompleteStyles.textContent = `
/* Fix for Awesomplete width issues */
.awesomplete {
    display: block !important;
    width: 100% !important;
}
.awesomplete > input {
    width: 100% !important;
}
.awesomplete > ul {
    width: 100% !important;
    box-sizing: border-box;
}
`;
document.head.appendChild(awesompleteStyles);

// Initialize all form components
function initializeFormComponents() {
    initializeFlatpickr();
    initializeAwesomplete();
}

// Initialize Flatpickr on date inputs
function initializeFlatpickr() {
    if (!window.flatpickr) return;
    
    // Default date picker
    const datePickers = document.querySelectorAll('[data-datepicker], .date-picker, input[type="date"]:not([data-no-flatpickr])');
    datePickers.forEach((element) => {
        if (!element._flatpickr) {
            flatpickr(element, {
                altInput: true,
                altFormat: 'd-m-Y',
                dateFormat: 'Y-m-d',
                monthSelectorType: 'static'
            });
        }
    });
    
    // Time picker
    const timePickers = document.querySelectorAll('[data-timepicker], .time-picker');
    timePickers.forEach((element) => {
        if (!element._flatpickr) {
            flatpickr(element, {
                enableTime: true,
                noCalendar: true,
                dateFormat: "h:i K",
            });
        }
    });
    
    // Date Time picker
    const dateTimePickers = document.querySelectorAll('[data-datetimepicker], .datetime-picker');
    dateTimePickers.forEach((element) => {
        if (!element._flatpickr) {
            flatpickr(element, {
                enableTime: true,
                altInput: true,
                altFormat: 'd-m-Y h:i K',
                dateFormat: 'Y-m-d H:i:S',
                monthSelectorType: 'static'
            });
        }
    });
}

// Initialize Awesomplete on autocomplete inputs
function initializeAwesomplete() {
    if (!window.Awesomplete) return;
    
    const autocompleteInputs = document.querySelectorAll('[data-autocomplete], .autocomplete-input');
    autocompleteInputs.forEach((element) => {
        if (!element.awesomplete) {
            const list = element.dataset.list ? JSON.parse(element.dataset.list) : [];
            const minChars = element.dataset.minChars ? parseInt(element.dataset.minChars) : 1;
            const maxItems = element.dataset.maxItems ? parseInt(element.dataset.maxItems) : 10;
            const autoFirst = element.dataset.autoFirst === 'true';
            
            new Awesomplete(element, {
                list: list,
                minChars: minChars,
                maxItems: maxItems,
                autoFirst: autoFirst
            });
        }
    });
}

// Initialize components on page load
document.addEventListener('DOMContentLoaded', initializeFormComponents);

// Re-initialize components when content is dynamically loaded
document.addEventListener('htmx:afterSwap', initializeFormComponents);
document.addEventListener('alpine:initialized', initializeFormComponents);

// Expose utility functions globally
window.formUtils = {
    initializeFormComponents,
    initializeFlatpickr,
    initializeAwesomplete
}; 