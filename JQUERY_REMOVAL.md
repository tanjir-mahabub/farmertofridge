# jQuery Shim Removal

As part of our ongoing effort to modernize the codebase, we've removed the jQuery shim (`jquery-shim.js`) and all its references. This document provides guidance on how to update your code to work without jQuery.

## What Was Removed

1. The jQuery shim file (`web/webassets/vendor/jquery-shim.js`)
2. The reference to the jQuery shim in `templates/_includes/_scripts.twig`
3. The jQuery CDN reference in `templates/_includes/_head.twig`
4. The jQuery shim entry in `copy-assets.js`

## Impact on DataTables

DataTables still requires jQuery to function. If you're using DataTables in a template, you'll need to add jQuery directly to that template. Add this before your DataTables script:

```html
<script type="text/javascript" charset="utf8" src="https://code.jquery.com/jquery-3.5.1.js"></script>
```

## Refactoring jQuery Code

When replacing jQuery with native JavaScript or Cash DOM, follow these guidelines:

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

## Using Cash DOM

For more complex DOM manipulation, we recommend using Cash DOM which provides a jQuery-like syntax:

```javascript
// Cash DOM (similar to jQuery)
cash('#id').addClass('active');
cash('.items').forEach(el => {
  // Do something with each element
});
```

## Future Considerations

- Consider adopting a modern data table library that doesn't depend on jQuery
- Use native JavaScript, Cash DOM, or Alpine.js for interactive components 