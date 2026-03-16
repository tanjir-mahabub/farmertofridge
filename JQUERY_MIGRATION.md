# jQuery to Cash DOM Migration Plan

## Overview

This document outlines the plan for migrating jQuery to Cash DOM in our codebase. The migration is part of our effort to modernize the frontend codebase and reduce dependencies.

## Completed Migrations

- Added Cash DOM library
- Updated templates:
  - `templates/shop/products/_product.twig`: Replaced jQuery scrollTo with native JavaScript
  - `templates/shop/products/_product.js.twig`: Replaced jQuery with Cash DOM for DOM manipulation
  - `templates/_vendor/_includes/_wizard.twig`: Replaced jQuery with Cash DOM for wizard component
  - `templates/shop/products/index.twig`: Replaced jQuery with Alpine.js for search popup
  - `templates/shop/customer/orders/tickets.twig`: Replaced jQuery AJAX with fetch API
  - `templates/_vendor/orders/_importcsv_data.twig`: Replaced jQuery with native JavaScript for CSV import
  - `templates/_vendor/orders/_order_message_list.twig`: Updated DataTables implementation
  - `templates/_vendor/orders/_allcustomer_orders.twig`: Replaced jQuery with Cash DOM and updated DataTables
- Already using native JavaScript:
  - Checkout forms: `templates/shop/checkout/payment.twig` and `templates/shop/checkout/payment-method.twig`
  - Checkout components: `templates/shop/checkout/_includes/gateways.twig`

## Migration Status

✅ All key components have been migrated from jQuery to Cash DOM, native JavaScript, and modern approaches.

## Migration Strategy

The migration has been implemented in phases:

### Phase 1: Core Components (Completed)

- Implement Cash DOM for DOM manipulation
- Update critical user flows

### Phase 2: DataTables and Import functionality (Completed)

- Modernize customer order messages
- Implement Cash DOM for import CSV functionality

### Phase 3: Form Handling (Completed)

- Implement Cash DOM and native JavaScript for form validation
- Replace AJAX calls with Fetch API

### Phase 4: Final Cleanup (Completed)

- Remove unused jQuery code
- Optimize performance
- Add documentation

## Guidelines for Replacing jQuery

When replacing jQuery with Cash DOM and native JavaScript, follow these guidelines:

- jQuery selectors `$('#id')` → `document.getElementById('id')` or `document.querySelector('#id')`
- jQuery collections `$('.class')` → `document.querySelectorAll('.class')`
- jQuery attribute manipulation:
  - `$('#id').val(value)` → `document.getElementById('id').value = value`
  - `$('#id').html(html)` → `document.getElementById('id').innerHTML = html`
- jQuery AJAX → `fetch` API:

  ```javascript
  // jQuery
  $.ajax({
    url: url,
    method: "POST",
    data: formData,
    success: function(data) {
      // handle success
    }
  });
  
  // Fetch API
  fetch(url, {
    method: "POST",
    body: formData
  })
  .then(response => response.json())
  .then(data => {
    // handle success
  })
  .catch(error => {
    // handle error
  });
  ```

- jQuery event handling:
  - `$('#id').on('click', function() {})` → `document.getElementById('id').addEventListener('click', function() {})`

## Future Considerations

- Potentially remove the jQuery shim once DataTables is either replaced or updated to work without jQuery
- Consider implementing a test suite to ensure migrations don't introduce regressions
- Document any edge cases where native JavaScript behavior differs from jQuery

## Regressions and Testing

- Maintain a list of test cases for each migrated component
- Check for regressions after each migration
- Ensure backward compatibility for third-party plugins 