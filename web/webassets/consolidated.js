/**
 * Consolidated JavaScript file for Farmer to Fridge
 * This file combines common functionality to reduce HTTP requests
 */

// Cookie handling functions
function setCookie(cname, cvalue, exdays) {
  const d = new Date();
  d.setTime(d.getTime() + (exdays * 24 * 60 * 60 * 1000));
  let expires = "expires=" + d.toUTCString();
  document.cookie = cname + "=" + cvalue + ";" + expires + ";path=/";
}

function getCookie(cname) {
  let name = cname + "=";
  let decodedCookie = decodeURIComponent(document.cookie);
  let ca = decodedCookie.split(';');
  for (let i = 0; i < ca.length; i++) {
    let c = ca[i];
    while (c.charAt(0) == ' ') {
      c = c.substring(1);
    }
    if (c.indexOf(name) == 0) {
      return c.substring(name.length, c.length);
    }
  }
  return "";
}

// Location search functions
function checkCookie() {
  let svd = getCookie("cookie");
  if (svd != "") {
    const locationsearch = document.getElementById('locationsearch');
    if (locationsearch) {
      locationsearch.value = svd;
    }
  }
}

function svcookie() {
  const locationsearch = document.getElementById('locationsearch');
  if (locationsearch) {
    const val = locationsearch.value || "closed";
    setCookie("cookie", val, 30);
    setCookie("srcpopup", val, 30);
  } else {
    // Even if there's no search input, mark the popup as seen
    setCookie("srcpopup", "closed", 30);
  }
}

// Location storage functions
const LOCATION_STORAGE_KEY = 'ftf_location';
const POPUP_STATE_KEY = 'ftf_popup_shown';

// Get stored location data
function getStoredLocation() {
  try {
    return JSON.parse(localStorage.getItem(LOCATION_STORAGE_KEY)) || {};
  } catch (e) {
    return {};
  }
}

// Save location data
function saveLocation(locationData) {
  // If string provided, try to parse into location object
  if (typeof locationData === 'string') {
    if (locationData === 'closed') {
      // Just marking popup as closed, don't update location
      markPopupAsShown();
      return;
    }
    
    const parts = locationData.split(',').map(p => p.trim());
    if (parts.length >= 2) {
      locationData = {
        suburb: parts[0],
        postcode: parts[1],
        display: locationData
      };
    } else {
      // Invalid format
      return;
    }
  }
  
  localStorage.setItem(LOCATION_STORAGE_KEY, JSON.stringify(locationData));
  markPopupAsShown();
}

// Mark the popup as shown to prevent it from appearing again
function markPopupAsShown() {
  localStorage.setItem(POPUP_STATE_KEY, 'true');
}

// Check if popup should be shown
function shouldShowPopup() {
  return localStorage.getItem(POPUP_STATE_KEY) !== 'true';
}

// Apply stored location to search field
function applyStoredLocation() {
  const locationsearch = document.getElementById('locationsearch');
  if (locationsearch) {
    const locationData = getStoredLocation();
    if (locationData.display) {
      locationsearch.value = locationData.display;
    }
  }
}

// Search popup functions
function openSearch() {
  const searchpopup = document.getElementById('searchpopup');
  if (searchpopup && window.Alpine) {
    const app = Alpine.getRoot(searchpopup).$data;
    app.searchOpen = true;
  }
}

function closeSearch() {
  const searchpopup = document.getElementById('searchpopup');
  if (searchpopup && window.Alpine) {
    const app = Alpine.getRoot(searchpopup).$data;
    app.searchOpen = false;
    markPopupAsShown();
  }
}

// Blog filter functions
function updateFilters(type, value) {
  // Parse current URL
window.updateFilters = function (type, value) {
  const url = new URL(window.location.href);
  const params = new URLSearchParams(url.search);

  // Preserve other filters
  if (value && value !== '') {
    params.set(type, value);
  } else {
    params.delete(type);
  }

  // Always reset pagination
  params.delete('page');

  // Rebuild final URL
  const newUrl =
    params.toString().length > 0
      ? `${url.pathname}?${params.toString()}`
      : url.pathname;

  window.location.href = newUrl;
};
}

// Product filter functions
function applyProductFilters() {
  const form = document.querySelector('.product-filters-form');
  if (form) {
    // Remove empty parameters to keep URL clean
    const formElements = form.elements;
    for (let i = 0; i < formElements.length; i++) {
      const element = formElements[i];
      if (element.value === '' && element.name !== 'l') {
        element.disabled = true;
      }
    }
    return true;
  }
}

// Show location selection modal
function showLocationModal() {
  const searchPopup = document.getElementById('searchpopup');
  if (searchPopup) {
    // Use Alpine.js to trigger the modal
    const alpineEl = searchPopup.closest('[x-data]');
    if (alpineEl) {
      Alpine.evaluate(alpineEl, 'searchOpen = true');
    } else {
      // Fallback if Alpine.js context isn't available
      searchPopup.style.display = 'block';
      searchPopup.classList.add('overlay');
    }
  }
}

// Handle location form submission
document.addEventListener('DOMContentLoaded', function() {
  // Focus location input when modal is shown
  const searchPopup = document.getElementById('searchpopup');
  const locationInput = document.getElementById('locationsearch');
  
  if (searchPopup && locationInput) {
    // Create a MutationObserver to watch for display changes
    const observer = new MutationObserver(function(mutations) {
      mutations.forEach(function(mutation) {
        if (mutation.attributeName === 'style' && 
            searchPopup.style.display === 'block') {
          // Focus on the input when modal becomes visible
          setTimeout(() => locationInput.focus(), 300);
        }
      });
    });
    
    // Start observing
    observer.observe(searchPopup, { attributes: true });
  }
  
  // Enable "Change Location" button functionality
  const changeLocationBtn = document.getElementById('change-location-btn');
  if (changeLocationBtn) {
    changeLocationBtn.addEventListener('click', function(e) {
      e.preventDefault();
      showLocationModal();
    });
  }
  
  // Initialize location search
  applyStoredLocation();
  
  // Initialize search popup if Alpine.js is available
  if (window.Alpine) {
    const searchpopup = document.getElementById('searchpopup');
    if (searchpopup) {
      Alpine.initTree(searchpopup);
    }
  }
  
  // Initialize Awesomplete for location search if available
  const locationsearch = document.getElementById('locationsearch');
  if (locationsearch && window.axios) {
    axios.get("/geojson/final_suburbs_data.json")
      .then((response) => { 
        let suburbs = response.data.map((suburb) => (suburb.name + ", " + suburb.pc));
        if (!suburbs.includes(locationsearch.value)) { 
          locationsearch.value = ""; 
        }
        if (window.Awesomplete) {
          if (locationsearch.awesomplete) {
            // Update list if Awesomplete already initialized
            locationsearch.awesomplete.list = suburbs;
          } else {
            new Awesomplete(locationsearch, { list: suburbs });
          }
        }
      });
  }
  
  // Collapsible tables
  const collapsibles = document.querySelectorAll('button.collapsible');
  
  collapsibles.forEach(button => {
    button.addEventListener('click', function() {
      this.classList.toggle('active');
      const content = this.nextElementSibling;
      
      if (content.classList.contains('active')) {
        content.classList.remove('active');
        content.style.maxHeight = '0';
      } else {
        content.classList.add('active');
        content.style.maxHeight = content.scrollHeight + 'px';
      }
    });
  });
  
  // Sortable tables
  const sortableTables = document.querySelectorAll('.table-sortable');
  
  sortableTables.forEach(table => {
    const headers = table.querySelectorAll('th');
    
    headers.forEach(header => {
      header.addEventListener('click', function() {
        const index = Array.from(this.parentNode.children).indexOf(this);
        const isAscending = !this.classList.contains('sort-asc');
        
        // Reset all headers
        headers.forEach(h => {
          h.classList.remove('sort-asc', 'sort-desc');
        });
        
        // Set the current header sort status
        this.classList.add(isAscending ? 'sort-asc' : 'sort-desc');
        
        // Get the tbody
        const tbody = table.querySelector('tbody');
        const rows = Array.from(tbody.querySelectorAll('tr'));
        
        // Sort the rows
        rows.sort((rowA, rowB) => {
          const cellA = rowA.querySelectorAll('td')[index].textContent.trim();
          const cellB = rowB.querySelectorAll('td')[index].textContent.trim();
          
          // Check if values are numeric
          const numA = parseFloat(cellA);
          const numB = parseFloat(cellB);
          
          if (!isNaN(numA) && !isNaN(numB)) {
            return isAscending ? numA - numB : numB - numA;
          }
          
          // Fall back to string comparison
          return isAscending 
            ? cellA.localeCompare(cellB) 
            : cellB.localeCompare(cellA);
        });
        
        // Reappend the rows in the new order
        rows.forEach(row => {
          tbody.appendChild(row);
        });
      });
    });
  });
  
  // Make tables responsive
  const tables = document.querySelectorAll('table:not(.table-responsive)');
  tables.forEach(table => {
    // Only wrap tables that aren't already in a .table-container
    if (!table.closest('.table-container')) {
      const wrapper = document.createElement('div');
      wrapper.className = 'table-container';
      table.parentNode.insertBefore(wrapper, table);
      wrapper.appendChild(table);
    }
  });
});

/**
 * Initialize the location system - check URL params, localStorage state,
 * and set up the system accordingly
 */
function initializeLocationSystem() {
  // Check URL for location parameter
  const urlParams = new URLSearchParams(window.location.search);
  const locationParam = urlParams.get('l');
  
  if (locationParam) {
    // Save location from URL parameter
    saveLocation(locationParam);
  } else {
    // Apply any stored location to the search field
    applyStoredLocation();
  }
}

/**
 * Get the user's location as a formatted string for display
 */
function getDisplayLocation() {
  const location = getStoredLocation();
  if (location.display) {
    return location.display;
  } else if (location.suburb && location.postcode) {
    return `${location.suburb}, ${location.postcode}`;
  }
  return '';
} 