/**
 * Material-UI Button Component for F2F
 * 
 * This component provides a standardized Material-UI Button implementation
 * that maps the site's existing button classes to Material-UI variants.
 * 
 * Usage:
 * 1. Include this script in your page
 * 2. Use the convertButtons() function to convert existing buttons
 * 3. Or use createMuiButton() to create new buttons programmatically
 */

document.addEventListener('DOMContentLoaded', function() {
  // Add Material-UI styles to the page
  const styleEl = document.createElement('style');
  styleEl.textContent = `
    .mui-button {
      font-family: 'Roboto', 'Inter', sans-serif;
      border-radius: 4px;
      text-transform: none;
      font-weight: 500;
      min-width: 64px;
      padding: 8px 16px;
      transition: background-color 250ms cubic-bezier(0.4, 0, 0.2, 1) 0ms,
                  box-shadow 250ms cubic-bezier(0.4, 0, 0.2, 1) 0ms,
                  border-color 250ms cubic-bezier(0.4, 0, 0.2, 1) 0ms,
                  color 250ms cubic-bezier(0.4, 0, 0.2, 1) 0ms;
      box-shadow: 0px 3px 1px -2px rgba(0,0,0,0.2),
                  0px 2px 2px 0px rgba(0,0,0,0.14),
                  0px 1px 5px 0px rgba(0,0,0,0.12);
      position: relative;
      box-sizing: border-box;
      outline: 0;
      cursor: pointer;
      user-select: none;
      vertical-align: middle;
      appearance: none;
      text-decoration: none;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      line-height: 1.75;
    }
    
    .mui-button:disabled {
      color: rgba(0, 0, 0, 0.26);
      box-shadow: none;
      background-color: rgba(0, 0, 0, 0.12);
      cursor: default;
      pointer-events: none;
    }
    
    .mui-button:hover {
      text-decoration: none;
      box-shadow: 0px 2px 4px -1px rgba(0,0,0,0.2),
                  0px 4px 5px 0px rgba(0,0,0,0.14),
                  0px 1px 10px 0px rgba(0,0,0,0.12);
    }
    
    .mui-button-contained {
      color: #fff;
      background-color: #1976d2;
    }
    
    .mui-button-contained:hover {
      background-color: #1565c0;
    }
    
    .mui-button-outlined {
      border: 1px solid rgba(25, 118, 210, 0.5);
      color: #1976d2;
      background-color: transparent;
      box-shadow: none;
    }
    
    .mui-button-outlined:hover {
      border: 1px solid #1976d2;
      background-color: rgba(25, 118, 210, 0.04);
      box-shadow: none;
    }
    
    .mui-button-text {
      color: #1976d2;
      background-color: transparent;
      box-shadow: none;
      padding: 6px 8px;
    }
    
    .mui-button-text:hover {
      background-color: rgba(25, 118, 210, 0.04);
      box-shadow: none;
    }
    
    .mui-button-primary {
      background-color: #1976d2;
      color: #fff;
    }
    
    .mui-button-primary:hover {
      background-color: #1565c0;
    }
    
    .mui-button-secondary {
      background-color: #9c27b0;
      color: #fff;
    }
    
    .mui-button-secondary:hover {
      background-color: #7b1fa2;
    }
    
    .mui-button-success {
      background-color: #2e7d32;
      color: #fff;
    }
    
    .mui-button-success:hover {
      background-color: #1b5e20;
    }
    
    .mui-button-error {
      background-color: #d32f2f;
      color: #fff;
    }
    
    .mui-button-error:hover {
      background-color: #c62828;
    }
    
    .mui-button-warning {
      background-color: #ed6c02;
      color: #fff;
    }
    
    .mui-button-warning:hover {
      background-color: #e65100;
    }
    
    .mui-button-info {
      background-color: #0288d1;
      color: #fff;
    }
    
    .mui-button-info:hover {
      background-color: #01579b;
    }
    
    .mui-button-large {
      padding: 12px 24px;
      font-size: 1rem;
    }
    
    .mui-button-small {
      padding: 4px 8px;
      font-size: 0.8125rem;
    }
    
    .mui-button-fullWidth {
      width: 100%;
    }
  `;
  document.head.appendChild(styleEl);
  
  // Start converting buttons if the autoConvert parameter is set
  if (window.muiAutoConvertButtons) {
    convertButtons();
  }
});

/**
 * Maps F2F button classes to Material-UI variants
 */
const buttonClassMap = {
  'btn-green': { variant: 'contained', color: 'success' },
  'btn-green': { variant: 'contained', color: 'primary' },
  'btn-red': { variant: 'contained', color: 'error' },
  'btn-yellow': { variant: 'contained', color: 'warning' },
  'btn-purple': { variant: 'contained', color: 'secondary' },
  'btn-light': { variant: 'outlined', color: 'primary' },
  'btn-dark': { variant: 'contained', color: 'primary' },
  'btn': { variant: 'contained', color: 'primary' }
};

/**
 * Converts all buttons on the page to Material-UI buttons
 */
function convertButtons() {
  // Find all buttons with the .btn class
  const buttons = document.querySelectorAll('.btn, .btn-green, .btn-green, .btn-red, .btn-yellow, .btn-purple, .btn-light, .btn-dark');
  
  buttons.forEach(button => {
    let variant = 'contained';
    let color = 'primary';
    
    // Determine the variant and color based on the button's classes
    for (const className in buttonClassMap) {
      if (button.classList.contains(className)) {
        variant = buttonClassMap[className].variant;
        color = buttonClassMap[className].color;
        break;
      }
    }
    
    // Check if the button is full width
    const isFullWidth = button.classList.contains('w-full');
    
    // Determine size
    let size = 'medium';
    if (button.classList.contains('text-xs') || button.classList.contains('text-sm')) {
      size = 'small';
    } else if (button.classList.contains('text-lg') || button.classList.contains('text-xl')) {
      size = 'large';
    }
    
    // Apply Material-UI classes
    button.classList.add('mui-button');
    button.classList.add(`mui-button-${variant}`);
    button.classList.add(`mui-button-${color}`);
    
    if (size !== 'medium') {
      button.classList.add(`mui-button-${size}`);
    }
    
    if (isFullWidth) {
      button.classList.add('mui-button-fullWidth');
    }
  });
}

/**
 * Creates a new Material-UI button element
 * 
 * @param {Object} options - Button options
 * @param {string} options.text - Button text
 * @param {string} options.variant - Button variant (contained, outlined, text)
 * @param {string} options.color - Button color (primary, secondary, success, error, warning, info)
 * @param {string} options.size - Button size (small, medium, large)
 * @param {boolean} options.fullWidth - Whether the button should be full width
 * @param {string} options.href - URL to navigate to when clicked (creates an <a> element)
 * @param {Function} options.onClick - Click handler function
 * @returns {HTMLElement} - The created button element
 */
function createMuiButton(options) {
  const {
    text = '',
    variant = 'contained',
    color = 'primary',
    size = 'medium',
    fullWidth = false,
    href = null,
    onClick = null
  } = options;
  
  // Create button or anchor element
  const el = href ? document.createElement('a') : document.createElement('button');
  
  // Set content
  el.textContent = text;
  
  // Add classes
  el.classList.add('mui-button');
  el.classList.add(`mui-button-${variant}`);
  el.classList.add(`mui-button-${color}`);
  
  if (size !== 'medium') {
    el.classList.add(`mui-button-${size}`);
  }
  
  if (fullWidth) {
    el.classList.add('mui-button-fullWidth');
  }
  
  // Set attributes and event handlers
  if (href) {
    el.setAttribute('href', href);
  }
  
  if (onClick) {
    el.addEventListener('click', onClick);
  }
  
  return el;
} 