/**
 * Form Validation Utility for Alpine.js
 * 
 * This script provides validation capabilities for forms using Alpine.js directives.
 */

document.addEventListener('alpine:init', () => {
    // Register the validate directive
    Alpine.directive('validate', (el, { modifiers, expression }, { evaluate }) => {
        // Initialize validation state for this form if first element with x-validate
        if (el.tagName === 'FORM') {
            initializeFormValidation(el);
        } else {
            // Add validation to individual form fields
            initializeFieldValidation(el, modifiers);
        }
    });

    // Make validation functions available to Alpine components
    Alpine.magic('validate', (el) => {
        return {
            isComplete: (form) => {
                // Find all required fields
                const requiredFields = form.querySelectorAll('[required]');
                let isValid = true;
                
                // Check each required field
                requiredFields.forEach(field => {
                    if (!validateField(field)) {
                        isValid = false;
                        // Show error message
                        showErrorMessage(field);
                    } else {
                        // Hide error message if field is valid
                        hideErrorMessage(field);
                    }
                });
                
                return isValid;
            },
            validateField: validateField,
            showError: showErrorMessage,
            hideError: hideErrorMessage
        };
    });
});

/**
 * Initialize validation for a form element
 */
function initializeFormValidation(form) {
    // Add submit event handler to perform validation
    form.addEventListener('submit', function(event) {
        const isValid = validateForm(form);
        
        // If not valid and has validate-on-submit modifier, prevent submission
        if (!isValid && form.hasAttribute('x-validate.validate-on-submit')) {
            event.preventDefault();
            event.stopPropagation();
            
            // Scroll to the first error
            const firstError = form.querySelector('.error-msg:not([hidden])');
            if (firstError) {
                firstError.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }
    });
}

/**
 * Initialize validation for a form field
 */
function initializeFieldValidation(field, modifiers) {
    // Add blur event handler to validate on field blur
    field.addEventListener('blur', function() {
        if (validateField(field)) {
            hideErrorMessage(field);
        } else {
            showErrorMessage(field);
        }
    });
    
    // Add change event handler
    field.addEventListener('change', function() {
        if (validateField(field)) {
            hideErrorMessage(field);
        } else {
            showErrorMessage(field);
        }
    });
}

/**
 * Validate an entire form
 */
function validateForm(form) {
    const requiredFields = form.querySelectorAll('[required]');
    let isValid = true;
    
    requiredFields.forEach(field => {
        if (!validateField(field)) {
            isValid = false;
            showErrorMessage(field);
        } else {
            hideErrorMessage(field);
        }
    });
    
    return isValid;
}

/**
 * Validate a single form field
 */
function validateField(field) {
    // Skip validation if the field is disabled or hidden
    if (field.disabled || field.type === 'hidden' && !field.hasAttribute('x-validate')) {
        return true;
    }
    
    // For hidden fields with x-validate, check if they have a value
    if (field.type === 'hidden' && field.hasAttribute('x-validate')) {
        return field.value.trim() !== '';
    }
    
    // Check if field is required and empty
    if (field.required && field.value.trim() === '') {
        return false;
    }
    
    // Validate based on field type
    switch (field.type) {
        case 'email':
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            return !field.required || field.value.trim() === '' || emailRegex.test(field.value);
            
        case 'number':
            return !field.required || field.value.trim() === '' || !isNaN(parseFloat(field.value));
            
        // Add more type validations as needed
    }
    
    // Default to valid
    return true;
}

/**
 * Show error message for a field
 */
function showErrorMessage(field) {
    // First, mark the field as invalid
    field.classList.add('is-invalid');
    
    // Get the error message
    let errorMsg = field.dataset.errorMsg || 'This field is required';
    
    // Try to find an existing error message element
    let errorEl = findErrorElement(field);
    
    // If no error element exists, create one
    if (!errorEl) {
        errorEl = document.createElement('div');
        errorEl.className = 'error-msg text-red-500 text-sm mt-1';
        errorEl.setAttribute('data-for', field.name || field.id);
        
        // Insert after the field or its container
        const fieldContainer = field.closest('.form-group') || field;
        fieldContainer.parentNode.insertBefore(errorEl, fieldContainer.nextSibling);
    }
    
    // Set the error message
    errorEl.textContent = errorMsg;
    errorEl.hidden = false;
}

/**
 * Hide error message for a field
 */
function hideErrorMessage(field) {
    // Remove invalid class
    field.classList.remove('is-invalid');
    
    // Find and hide error element
    const errorEl = findErrorElement(field);
    if (errorEl) {
        errorEl.hidden = true;
    }
}

/**
 * Find the error element associated with a field
 */
function findErrorElement(field) {
    // Try to find by data-for attribute
    const fieldId = field.name || field.id;
    return document.querySelector(`.error-msg[data-for="${fieldId}"]`);
} 