/**
 * Checkout JavaScript for Farmer to Fridge
 */

document.addEventListener('DOMContentLoaded', function() {
  // Payment form processing flag
  const initPaymentForm = () => {
    const paymentForm = document.querySelector('#paymentForm');
    if (!paymentForm) return;

    // Only allow the payment form submit to be triggered once
    paymentForm.addEventListener('submit', function(ev) {
      if (paymentForm.dataset.processing) {
        ev.preventDefault();
        return false;
      }

      // Add loading state
      const submitBtn = paymentForm.querySelector('button[type="submit"]');
      if (submitBtn) {
        const originalText = submitBtn.innerHTML;
        submitBtn.innerHTML = '<span class="spinner"></span> Processing...';
        submitBtn.disabled = true;
        
        // Add a timeout to prevent indefinite loading if something goes wrong
        setTimeout(() => {
          if (paymentForm.dataset.processing) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
            delete paymentForm.dataset.processing;
          }
        }, 30000); // 30 seconds timeout
      }

      paymentForm.dataset.processing = 'true';
    });
    
    // Watch for Stripe errors
    const paymentErrors = document.getElementById('payment-errors');
    if (paymentErrors) {
      document.addEventListener('stripe-error', function(e) {
        console.error('Stripe payment error:', e.detail);
        if (paymentErrors && e.detail) {
          paymentErrors.textContent = e.detail;
          paymentErrors.classList.remove('hidden');
          
          // Reset form processing state
          const submitBtn = paymentForm.querySelector('button[type="submit"]');
          if (submitBtn) {
            submitBtn.innerHTML = 'Try Again';
            submitBtn.disabled = false;
          }
          delete paymentForm.dataset.processing;
        }
      });
    }
  };

  // Handle payment method selection
  const initPaymentMethodSelection = () => {
    const paymentSources = document.querySelectorAll('[name="paymentSourceId"]');
    const gateways = document.querySelectorAll('[name="gatewayId"]');
    
    if (paymentSources.length && gateways.length) {
      const deselectPaymentSources = () => {
        paymentSources.forEach(el => { el.checked = false; });
      };

      const deselectGateways = () => {
        gateways.forEach(el => { el.checked = false; });
      };

      paymentSources.forEach(el => {
        el.addEventListener('change', () => {
          if (el.checked) deselectGateways();
        });
      });

      gateways.forEach(el => {
        el.addEventListener('change', () => {
          if (el.checked) deselectPaymentSources();
        });
      });
    }
  };

  // Handle success/error messages
  const initMessageHandling = () => {
    // Clear success/error messages after 5 seconds
    const messages = document.querySelectorAll('.alert-red, .alert-green, .bg-red-500, .bg-green-500');
    if (messages.length) {
      setTimeout(() => {
        messages.forEach(message => {
          message.classList.add('opacity-0', 'transition-opacity');
          setTimeout(() => message.remove(), 500);
        });
      }, 5000);
    }
  };
  
  // Handle partial payment field
  // const initPartialPayment = () => {
  //   const paymentAmountField = document.getElementById('paymentAmount');
  //   if (!paymentAmountField) return;
    
  //   // Format as currency on blur
  //   paymentAmountField.addEventListener('blur', function() {
  //     let value = this.value.replace(/[^\d.]/g, '');
  //     if (value && !isNaN(value)) {
  //       this.value = parseFloat(value).toFixed(2);
  //     }
  //   });
  // };

  // // Handle address preservation during payment
  // const initAddressPreservation = () => {
  //   // Get payment form
  //   const paymentForm = document.getElementById('paymentForm');
  //   if (!paymentForm) return;

  //   // Create backup of cart's address data
  //   let shippingAddressData = null;
  //   let billingAddressData = null;

  //   // Function to store address data from the page
  //   const storeAddressData = () => {
  //     // Look for shipping address in order summary
  //     const shippingAddressEl = document.querySelector('.order-summary .shipping-address');
  //     if (shippingAddressEl) {
  //       shippingAddressData = shippingAddressEl.textContent;
  //     }

  //     // Look for billing address in order summary
  //     const billingAddressEl = document.querySelector('.order-summary .billing-address');
  //     if (billingAddressEl) {
  //       billingAddressData = billingAddressEl.textContent;
  //     }

  //     // Store in localStorage for redundancy
  //     if (shippingAddressData) {
  //       localStorage.setItem('checkout_shipping_address', shippingAddressData);
  //     }
  //     if (billingAddressData) {
  //       localStorage.setItem('checkout_billing_address', billingAddressData);
  //     }
      
  //     // Add hidden fields to the form to ensure data is preserved
  //     if (shippingAddressData) {
  //       const hiddenShippingField = document.createElement('input');
  //       hiddenShippingField.type = 'hidden';
  //       hiddenShippingField.name = 'preservedShippingAddress';
  //       hiddenShippingField.value = shippingAddressData;
  //       paymentForm.appendChild(hiddenShippingField);
  //     }
      
  //     if (billingAddressData) {
  //       const hiddenBillingField = document.createElement('input');
  //       hiddenBillingField.type = 'hidden';
  //       hiddenBillingField.name = 'preservedBillingAddress';
  //       hiddenBillingField.value = billingAddressData;
  //       paymentForm.appendChild(hiddenBillingField);
  //     }
  //   };

  //   // Store address data before form submission
  //   paymentForm.addEventListener('submit', function(e) {
  //     storeAddressData();
  //   });
  // };

  // Initialize checkout components
  initPaymentForm();
  initPaymentMethodSelection();
  initMessageHandling();
  // initPartialPayment();

  
  // Track page loaded event for analytics
  if (typeof dataLayer !== 'undefined') {
    dataLayer.push({
      'event': 'checkoutPageView',
      'pageType': 'checkout'
    });
  }
}); 