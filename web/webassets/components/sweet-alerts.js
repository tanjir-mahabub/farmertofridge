/**
 * SweetAlert2 Utility for F2F
 * 
 * This utility provides standardized SweetAlert2 alerts with consistent styling
 * and behavior across the site.
 * 
 * Usage:
 * 1. Include this script in your page
 * 2. Use the provided functions to show alerts
 */

document.addEventListener('DOMContentLoaded', function() {
  // Set default SweetAlert2 options
  if (window.Swal) {
    Swal.mixin({
      customClass: {
        confirmButton: 'mui-button mui-button-contained mui-button-primary',
        cancelButton: 'mui-button mui-button-outlined mui-button-primary',
        denyButton: 'mui-button mui-button-contained mui-button-error'
      },
      buttonsStyling: false,
      confirmButtonText: 'OK',
      cancelButtonText: 'Cancel',
      reverseButtons: true
    });
  }
});

/**
 * Shows a success alert
 * 
 * @param {string} title - Alert title
 * @param {string} message - Alert message
 * @param {Function} onConfirm - Callback when confirmed
 */
function showSuccessAlert(title, message, onConfirm = null) {
  Swal.fire({
    icon: 'success',
    title: title,
    text: message,
    confirmButtonText: 'OK'
  }).then(result => {
    if (result.isConfirmed && onConfirm) {
      onConfirm();
    }
  });
}

/**
 * Shows an error alert
 * 
 * @param {string} title - Alert title
 * @param {string} message - Alert message
 * @param {Function} onConfirm - Callback when confirmed
 */
function showErrorAlert(title, message, onConfirm = null) {
  Swal.fire({
    icon: 'error',
    title: title,
    text: message,
    confirmButtonText: 'OK'
  }).then(result => {
    if (result.isConfirmed && onConfirm) {
      onConfirm();
    }
  });
}

/**
 * Shows a warning alert
 * 
 * @param {string} title - Alert title
 * @param {string} message - Alert message
 * @param {Function} onConfirm - Callback when confirmed
 */
function showWarningAlert(title, message, onConfirm = null) {
  Swal.fire({
    icon: 'warning',
    title: title,
    text: message,
    confirmButtonText: 'OK'
  }).then(result => {
    if (result.isConfirmed && onConfirm) {
      onConfirm();
    }
  });
}

/**
 * Shows an info alert
 * 
 * @param {string} title - Alert title
 * @param {string} message - Alert message
 * @param {Function} onConfirm - Callback when confirmed
 */
function showInfoAlert(title, message, onConfirm = null) {
  Swal.fire({
    icon: 'info',
    title: title,
    text: message,
    confirmButtonText: 'OK'
  }).then(result => {
    if (result.isConfirmed && onConfirm) {
      onConfirm();
    }
  });
}

/**
 * Shows a confirmation alert
 * 
 * @param {string} title - Alert title
 * @param {string} message - Alert message
 * @param {string} confirmText - Confirm button text
 * @param {string} cancelText - Cancel button text
 * @param {Function} onConfirm - Callback when confirmed
 * @param {Function} onCancel - Callback when canceled
 */
function showConfirmAlert(title, message, confirmText = 'Yes', cancelText = 'No', onConfirm = null, onCancel = null) {
  Swal.fire({
    icon: 'question',
    title: title,
    text: message,
    showCancelButton: true,
    confirmButtonText: confirmText,
    cancelButtonText: cancelText
  }).then(result => {
    if (result.isConfirmed && onConfirm) {
      onConfirm();
    } else if (result.isDismissed && onCancel) {
      onCancel();
    }
  });
}

/**
 * Shows a delete confirmation alert
 * 
 * @param {string} title - Alert title
 * @param {string} message - Alert message
 * @param {Function} onConfirm - Callback when confirmed
 * @param {Function} onCancel - Callback when canceled
 */
function showDeleteConfirmAlert(title, message, onConfirm = null, onCancel = null) {
  Swal.fire({
    icon: 'warning',
    title: title || 'Are you sure?',
    text: message || 'This action cannot be undone.',
    showCancelButton: true,
    confirmButtonText: 'Delete',
    cancelButtonText: 'Cancel'
  }).then(result => {
    if (result.isConfirmed && onConfirm) {
      onConfirm();
    } else if (result.isDismissed && onCancel) {
      onCancel();
    }
  });
}

/**
 * Shows a toast notification
 * 
 * @param {string} message - Toast message
 * @param {string} icon - Toast icon (success, error, warning, info, question)
 * @param {number} duration - Toast duration in milliseconds
 */
function showToast(message, icon = 'success', duration = 3000) {
  const Toast = Swal.mixin({
    toast: true,
    position: 'top-end',
    showConfirmButton: false,
    timer: duration,
    timerProgressBar: true,
    didOpen: (toast) => {
      toast.addEventListener('mouseenter', Swal.stopTimer);
      toast.addEventListener('mouseleave', Swal.resumeTimer);
    }
  });
  
  Toast.fire({
    icon: icon,
    title: message
  });
}

/**
 * Shows an input prompt
 * 
 * @param {string} title - Prompt title
 * @param {string} message - Prompt message
 * @param {string} inputType - Input type (text, email, password, etc.)
 * @param {string} placeholder - Input placeholder
 * @param {Function} onConfirm - Callback when confirmed with input value
 * @param {Function} onCancel - Callback when canceled
 */
function showPrompt(title, message, inputType = 'text', placeholder = '', onConfirm = null, onCancel = null) {
  Swal.fire({
    title: title,
    text: message,
    input: inputType,
    inputPlaceholder: placeholder,
    showCancelButton: true,
    confirmButtonText: 'OK',
    cancelButtonText: 'Cancel',
    inputValidator: (value) => {
      if (!value) {
        return 'Please enter a value';
      }
    }
  }).then(result => {
    if (result.isConfirmed && onConfirm) {
      onConfirm(result.value);
    } else if (result.isDismissed && onCancel) {
      onCancel();
    }
  });
} 