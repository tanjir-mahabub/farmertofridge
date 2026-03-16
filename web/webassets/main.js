function clamp(_num,_min,_max) {
    return Math.min(Math.max(_num, _min), _max);
}

function template_clone(_selector) {
    let el = document.querySelector("template"+_selector);
    return el ? el.content.cloneNode(true).children[0] : null;
}

function html_to_element(html) {
    let temp = document.createElement('template');
    html = html.trim();
    temp.innerHTML = html;
    return temp.content.firstChild;
}

function element_get_index(_element) {
    return Array.from(_element.parentElement.children).indexOf(_element);
}

function swap(_array, _index1, _index2) {
    if ((_index1 < 0) || (_index2 < 0) || (_index1 >= _array.length) || (_index2 >= _array.length)) { return false; }
    let _a = _array[_index1];
    _array[_index1] = _array[_index2];
    _array[_index2] = _a;
    return true;
}

function sortableswap(_sortable, _index1, _index2) {
    let _order = _sortable.toArray();
    if (swap(_order, _index1, _index2)) {
        _sortable.sort(_order, true);
    }
}

function sortable_swap_next(_sortable_item_element) {
    let _sb = Sortable.get(_sortable_item_element.parentElement);
    let _idx = element_get_index(_sortable_item_element);
    sortableswap(_sb, _idx, _idx + 1);
}

function sortable_swap_prev(_sortable_item_element) {
    let _sb = Sortable.get(_sortable_item_element.parentElement);
    let _idx = element_get_index(_sortable_item_element);
    sortableswap(_sb, _idx, _idx - 1);
}

function craft_money_value(_value) {
    //Takes decimal number or string and converts it for sending to craft
    //(e.g. "7,152.43" => "715243")
    if (typeof _value === 'string') {
        _value = parseFloat(_value.replace(/,/g, ''));
        if (isNaN(_value)) { 
            _value = 0; 
        }
    }
    return (_value).toString();
}

function __sticky_stuck() {
    let _els = document.querySelectorAll(".sticky");

    _els.forEach((_el) => {
        //console.log(_el);
        let _observer = new IntersectionObserver(
            ([e]) => e.target.dataset.sticky = (e.intersectionRatio < 1),
            { rootMargin: '-1px 0px 0px 0px', threshold: [1] }
        );

        _observer.observe(_el);
    });
}

function open_modal(_element_id) {
    let _el = document.getElementById(_element_id);
    if (_el) {
        let _apdata = Alpine.$data(_el);
        _apdata.open_modal();
        return _apdata;
    }
    console.log("global open modal: " + _element_id);

    return false;
}

function close_modal(_element_id) {
    let _el = document.getElementById(_element_id);
    if (_el) {
        let _apdata = Alpine.$data(_el);
        _apdata.close_modal();
        return _apdata;
    }
    console.log("global close modal");
    return false;
}

function wrap_element(el, wrapper) {
    el.parentNode.insertBefore(wrapper, el);
    wrapper.appendChild(el);
}

function alp_call(_el, _method_name, _args = []) {
    let _alpdata = Alpine.$data($(_el).get(0));
    let _af = _alpdata[_method_name];
    let _result = (_af == undefined) ? undefined : _af.apply(_alpdata,_args);
    return _result;
}

function alp_binds(_el, _binds) {
    Alpine.bind(_el,() => (_binds));
}

//This ensures that relevant events are triggered when updating input value in JS (e.g. validation)
function set_input_value(_el, _value) {
    if (typeof _el === 'string') {
        _el = document.querySelector("[name='"+_el+"']");
        // If element is still not found, try using jQuery as fallback
        if (!_el && typeof $ !== 'undefined') {
            _el = $("[name='"+_el+"']").get(0);
        }
    }
    if (_el) {
        _value = (_value === null || _value === undefined) ? "" : _value;
        let _oldvalue = _el.value;
        //only trigger on change
        if (_oldvalue != _value) {
            _el.value = _value;
            _el.dispatchEvent(new Event('change'));
            _el.dispatchEvent(new Event('blur'));
        }
    } else {
        console.warn('Element not found for set_input_value');
    }
}

window.addEventListener("load", (event) => {
    __sticky_stuck();
    modals = 0;
    
    // Initialize Flatpickr on all date-related inputs
    let dateinputs = document.querySelectorAll('[data-datepicker], .date-picker, input[type="date"]');
    dateinputs.forEach((dateinput) => {
        if (!dateinput._flatpickr) { // Only initialize if not already initialized
            flatpickr(dateinput, {
                altInput: true,
                altFormat: 'd-m-Y',
                dateFormat: 'Y-m-d',
                monthSelectorType: 'static'
            });
        }
    });

    let timeinputs = document.querySelectorAll('[data-timepicker], .time-picker');
    timeinputs.forEach((timeinput) => {
        if (!timeinput._flatpickr) { // Only initialize if not already initialized
            flatpickr(timeinput, {
                enableTime: true,
                noCalendar: true,
                dateFormat: "h:i K",
            });
        }
    });
    
    // Initialize Awesomplete on text inputs with autocomplete
    let autocompleteinputs = document.querySelectorAll('input[data-autocomplete], .autocomplete-input');
    autocompleteinputs.forEach((input) => {
        if (!input.awesomplete) { // Only initialize if not already initialized
            const list = input.dataset.list ? JSON.parse(input.dataset.list) : [];
            new Awesomplete(input, {
                list: list,
                minChars: 1,
                maxItems: 10,
                autoFirst: true
            });
        }
    });
});

// Add a global fallback for sidebar
if (!window.sidebar) {
    window.sidebar = {
        open: false,
        binds: {
            ['@show-sidebar.window'](event) {
                console.log('Sidebar not fully initialized');
            },
            ['@toggle-sidebar.window'](event) {
                console.log('Sidebar not fully initialized');
            }
        }
    };
}

document.addEventListener('alpine:init', () => {
    // Alpine components are now defined in alpine-components.js
});

// function exportRunData(runId, runName) {
//     fetch(`v/orders/export/${runId}`)
//       .then(response => response.blob())
//       .then(blob => {
//         const url = window.URL.createObjectURL(blob);
//         const a = document.createElement('a');
//         a.href = url;
//         a.download = `${runName}_export.csv`;
//         document.body.appendChild(a);
//         a.click();
//         a.remove();
//       })
//       .catch(error => console.error('Error:', error));
//   }

  function exportRunData(runId, runName) {
    Swal.fire({
      title: 'Export Confirmation',
      text: `Do you really want to export the data for ${runName}?`,
      icon: 'question',
      showCancelButton: true,
      confirmButtonText: 'Yes, export it!',
      cancelButtonText: 'Cancel'
    }).then((result) => {
      if (result.isConfirmed) {
        // User confirmed, proceed with the export
        fetch(`v/orders/export/${runId}`)
          .then(response => response.blob())
          .then(blob => {
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${runName}_export.csv`;
            document.body.appendChild(a);
            a.click();
            a.remove();
          })
          .catch(error => console.error('Error:', error));
      }
    });
  }

//   function exportRunData(runId, runName) {
//     Swal.fire({
//         title: 'Export Confirmation',
//         text: `Are you sure you want to export the data for this run, ${runName}?`,
//         icon: 'question',
//         showCancelButton: true,
//         confirmButtonText: 'Yes, export it!',
//         cancelButtonText: 'Cancel'
//     }).then((result) => {
//         if (result.isConfirmed) {
//             // User confirmed, proceed with the export
//             fetch(`/v/runs/export?id=${runId}`)
//                 .then(response => response.blob())
//                 .then(blob => {
//                     const url = window.URL.createObjectURL(new Blob([blob]));
//                     const a = document.createElement('a');
//                     a.href = url;
//                     a.download = `${runName}_export.csv`;
//                     document.body.appendChild(a);
//                     a.click();
//                     a.remove();
//                 })
//                 .catch(error => console.error('Error:', error));
//         }
//     });
//     }

// Initialize Material-UI components
document.addEventListener('DOMContentLoaded', function() {
  // Auto-convert buttons to Material-UI buttons
  if (typeof convertButtons === 'function') {
    window.muiAutoConvertButtons = true;
  }
  
  // Initialize Flatpickr on date inputs
  if (window.flatpickr) {
    flatpickr('.date-picker', {
      dateFormat: 'Y-m-d',
      allowInput: true
    });
  }
  
  // Initialize Awesomplete on autocomplete inputs
  if (window.Awesomplete) {
    document.querySelectorAll('.autocomplete').forEach(input => {
      const dataList = input.getAttribute('data-list');
      if (dataList) {
        const list = JSON.parse(dataList);
        new Awesomplete(input, {
          list: list,
          minChars: 1,
          autoFirst: true
        });
      }
    });
  }
  
  // Add "Add Address" prompt for users without addresses
  const addressSections = document.querySelectorAll('.address-section');
  addressSections.forEach(section => {
    const noAddressAlert = section.querySelector('.no-address-alert');
    if (noAddressAlert) {
      const addAddressBtn = noAddressAlert.querySelector('.add-address-btn');
      if (addAddressBtn) {
        addAddressBtn.addEventListener('click', function() {
          window.location.href = '/shop/customer/settings/addresses/edit';
        });
      }
    }
  });
  
  // Make "Add to Order" button full-width
  const addToOrderButtons = document.querySelectorAll('.add-to-order-button');
  addToOrderButtons.forEach(button => {
    button.classList.add('w-full');
  });
  
  // Show onboarding tour for first-time visitors
  if (window.driver) {
    // Detect page type and show appropriate tour for initially visible elements
    if (document.querySelector('.product-page')) {
      setTimeout(() => {
        startProductPageOnboarding();
      }, 1000);
    } else if (document.querySelector('#paymentForm') || document.location.href.includes('/checkout/')) {
      setTimeout(() => {
        startCheckoutOnboarding();
      }, 1000);
    }
    
    // Set up a MutationObserver to detect when the cutsheet modal becomes visible
    const modalObserver = new MutationObserver((mutations) => {
      mutations.forEach((mutation) => {
        if (mutation.type === 'attributes' && 
            mutation.attributeName === 'class' && 
            mutation.target.id === 'cutsheet_modal') {
          
          const modalElement = mutation.target;
          // Check if the modal is now visible (doesn't have the 'hidden' class)
          if (!modalElement.classList.contains('hidden') && 
              !isOnboardingCompleted('cut-sheet')) {
            
            // Wait a short moment for modal content to be fully rendered
            setTimeout(() => {
              startCutSheetOnboarding();
            }, 500);
            
            // Disconnect observer after triggering onboarding
            modalObserver.disconnect();
          }
        }
      });
    });
    
    // Start observing for the cutsheet modal
    const cutsheetModal = document.getElementById('cutsheet_modal');
    if (cutsheetModal) {
      modalObserver.observe(cutsheetModal, { 
        attributes: true,
        attributeFilter: ['class'] 
      });
    }
  }
  
  // Optional: Listen for onboarding completion events
  document.addEventListener('onboardingComplete', (event) => {
    console.log(`Onboarding complete: ${event.detail.id}`);
    // You can do additional actions here when onboarding completes
  });
});