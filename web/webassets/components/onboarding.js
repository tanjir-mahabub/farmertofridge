// /**
//  * Onboarding Utility for F2F
//  * 
//  * This utility provides standardized onboarding experiences using Driver.js
//  * for step-by-step guides.
//  * 
//  * Usage:
//  * 1. Include this script in your page
//  * 2. Define your steps
//  * 3. Call startOnboarding() with your steps
//  */

// // Store driver instances
// const driverInstances = {};

// // Storage key prefix for onboarding completion status
// const STORAGE_PREFIX = 'onboarding_complete_';

// /**
//  * Creates a new onboarding tour
//  * 
//  * @param {string} id - Tour ID
//  * @param {Object} options - Tour options
//  * @returns {Object} - Driver.js instance
//  */
// function createOnboardingTour(id, options = {}) {
//   if (!window.driver) {
//     console.error('Driver.js is not loaded');
//     return null;
//   }
  
//   const defaultOptions = {
//     animate: true,
//     opacity: 0.75,
//     padding: 10,
//     allowClose: true,
//     overlayClickNext: false,
//     doneBtnText: 'Done',
//     closeBtnText: 'Close',
//     nextBtnText: 'Next',
//     prevBtnText: 'Previous',
//     showButtons: true,
//     keyboardControl: true,
//     onHighlightStarted: (element) => {
//       // Scroll to element if it's not in view
//       if (element && !isElementInViewport(element)) {
//         element.scrollIntoView({
//           behavior: 'smooth',
//           block: 'center'
//         });
//       }
//     },
//     onDestroyed: (element, step, driverObj) => {
//       // Mark this specific onboarding as complete when tour ends
//       localStorage.setItem(STORAGE_PREFIX + id, 'true');
      
//       // Trigger an event when onboarding completes
//       const event = new CustomEvent('onboardingComplete', { 
//         detail: { id, element, step, driverObj }
//       });
//       document.dispatchEvent(event);
//     }
//   };
  
//   const mergedOptions = { ...defaultOptions, ...options };
//   const driverObj = window.driver.js.driver(mergedOptions);
  
//   driverInstances[id] = driverObj;
//   return driverObj;
// }

// /**
//  * Starts an onboarding tour
//  * 
//  * @param {string} id - Tour ID
//  * @param {Array} steps - Tour steps
//  * @param {Object} options - Tour options
//  * @param {boolean} force - Force start even if already completed
//  */
// function startOnboarding(id, steps, options = {}, force = false) {
//   // Check if this specific onboarding has been completed
//   if (!force && localStorage.getItem(STORAGE_PREFIX + id) === 'true') {
//     return; // Skip if already completed and not forced
//   }
  
//   let driverObj = driverInstances[id];
  
//   if (!driverObj) {
//     driverObj = createOnboardingTour(id, options);
//   }
  
//   if (driverObj) {
//     driverObj.setSteps(steps);
//     driverObj.drive();
//   }
// }

// /**
//  * Checks if an onboarding tour has been completed
//  * 
//  * @param {string} id - Tour ID
//  * @returns {boolean} - Whether the tour has been completed
//  */
// function isOnboardingCompleted(id) {
//   return localStorage.getItem(STORAGE_PREFIX + id) === 'true';
// }

// /**
//  * Reset onboarding completion status for a specific tour or all tours
//  * 
//  * @param {string|null} id - Tour ID, or null to reset all
//  */
// function resetOnboarding(id = null) {
//   if (id) {
//     localStorage.removeItem(STORAGE_PREFIX + id);
//   } else {
//     // Clear all onboarding statuses
//     for (let i = 0; i < localStorage.length; i++) {
//       const key = localStorage.key(i);
//       if (key.startsWith(STORAGE_PREFIX)) {
//         localStorage.removeItem(key);
//       }
//     }
//   }
// }

// /**
//  * Checks if an element is in the viewport
//  * 
//  * @param {HTMLElement} element - Element to check
//  * @returns {boolean} - Whether the element is in the viewport
//  */
// function isElementInViewport(element) {
//   const rect = element.getBoundingClientRect();
  
//   return (
//     rect.top >= 0 &&
//     rect.left >= 0 &&
//     rect.bottom <= (window.innerHeight || document.documentElement.clientHeight) &&
//     rect.right <= (window.innerWidth || document.documentElement.clientWidth)
//   );
// }

// /**
//  * Creates a product page onboarding tour
//  */
// function startProductPageOnboarding() {
//   const steps = [
//     {
//       element: '.product-image-carousel',
//       popover: {
//         title: 'Product Images',
//         description: 'View multiple images of the product by navigating through the carousel.',
//         position: 'right'
//       }
//     },
//     {
//       element: '.product-description',
//       popover: {
//         title: 'Product Description',
//         description: 'Learn more about the product and its features.',
//         position: 'bottom'
//       }
//     },
//     {
//       element: '.dressed-weight-info',
//       popover: {
//         title: 'Dressed Weight Information',
//         description: 'Understand what dressed weight means and how it affects your purchase.',
//         position: 'top'
//       }
//     },
//     {
//       element: '.add-to-order-button',
//       popover: {
//         title: 'Add to Order',
//         description: 'Click here to add this product to your order.',
//         position: 'top'
//       }
//     }
//   ];
  
//   startOnboarding('product-page', steps);
// }

// /**
//  * Creates a checkout page onboarding tour
//  */
// function startCheckoutOnboarding() {
//   const steps = [
//     {
//       element: '.card',
//       popover: {
//         title: 'Order Review',
//         description: 'Review your order items, subtotal, and other charges before completing your purchase.',
//         position: 'right'
//       }
//     },
//     {
//       element: '#paymentForm',
//       popover: {
//         title: 'Payment Information',
//         description: 'Enter your payment details to complete your purchase.',
//         position: 'bottom'
//       }
//     },
//     {
//       element: '.gateway-payment-form',
//       popover: {
//         title: 'Payment Options',
//         description: 'Select your preferred payment method for this order.',
//         position: 'left'
//       }
//     },
//     {
//       element: 'button[type="submit"]',
//       popover: {
//         title: 'Complete Purchase',
//         description: 'Click here to submit your payment and complete your purchase.',
//         position: 'top'
//       }
//     }
//   ];
  
//   startOnboarding('checkout-page', steps);
// }

// /**
//  * Creates a cut sheet onboarding tour
//  */
// function startCutSheetOnboarding() {
//   // First check if the modal is actually visible to avoid errors
//   const cutsheetModal = document.getElementById('cutsheet_modal');
//   if (!cutsheetModal || cutsheetModal.classList.contains('hidden')) {
//     console.log('Cutsheet modal is not open, cannot start onboarding');
//     return;
//   }
  
//   const steps = [
//     {
//       element: '#cutsheet_modal .modal-header',
//       popover: {
//         title: 'Cut Sheet Details',
//         description: 'This modal shows your cut sheet information where you can see how your meat will be prepared.',
//         position: 'bottom'
//       }
//     },
//     {
//       element: '#cutsheetsummary',
//       popover: {
//         title: 'Cut Sheet Summary',
//         description: 'Here you can view the summary of your cut sheet options.',
//         position: 'right'
//       }
//     },
//     {
//       element: '.modal-footer .btn-green',
//       popover: {
//         title: 'Close When Done',
//         description: 'Click here when you\'re done reviewing your cut sheet.',
//         position: 'top'
//       }
//     }
//   ];
  
//   // Use force=true to ensure it runs even if someone accidentally marked it complete
//   startOnboarding('cut-sheet', steps, {
//     onDestroyed: (element, step, driverObj) => {
//       // When onboarding is destroyed, we don't want to close the modal
//       // Just mark it as complete
//       localStorage.setItem(STORAGE_PREFIX + 'cut-sheet', 'true');
      
//       // Trigger event
//       const event = new CustomEvent('onboardingComplete', { 
//         detail: { id: 'cut-sheet', element, step, driverObj }
//       });
//       document.dispatchEvent(event);
//     }
//   }, true);
// }

// // Make functions available globally
// window.startOnboarding = startOnboarding;
// window.isOnboardingCompleted = isOnboardingCompleted;
// window.resetOnboarding = resetOnboarding;
// window.startProductPageOnboarding = startProductPageOnboarding;
// window.startCheckoutOnboarding = startCheckoutOnboarding;
// window.startCutSheetOnboarding = startCutSheetOnboarding;

// /**
//  * Helper function to show cutsheet onboarding when the modal is opened via button click
//  * This can be added to button onclick handlers if needed
//  */
// window.showCutSheetHelp = function() {
//   resetOnboarding('cut-sheet');
//   setTimeout(() => {
//     startCutSheetOnboarding();
//   }, 300); // Short delay to ensure modal is fully open
// }; 