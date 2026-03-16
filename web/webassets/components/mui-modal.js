/**
 * Material-UI Modal Component for F2F
 * 
 * This component provides a standardized Material-UI Modal implementation
 * that can be used to replace the existing modal component.
 * 
 * Usage:
 * 1. Include this script in your page
 * 2. Create a modal using the createMuiModal() function
 * 3. Control the modal with openMuiModal(), closeMuiModal(), etc.
 */

document.addEventListener('DOMContentLoaded', function() {
  // Add Material-UI modal styles to the page
  const styleEl = document.createElement('style');
  styleEl.textContent = `
    .mui-modal-backdrop {
      position: fixed;
      top: 0;
      left: 0;
      right: 0;
      bottom: 0;
      background-color: rgba(0, 0, 0, 0.5);
      z-index: 1300;
      display: flex;
      align-items: center;
      justify-content: center;
      opacity: 0;
      visibility: hidden;
      transition: opacity 0.3s ease, visibility 0.3s ease;
    }
    
    .mui-modal-backdrop.open {
      opacity: 1;
      visibility: visible;
    }
    
    .mui-modal {
      background-color: #fff;
      border-radius: 4px;
      box-shadow: 0px 11px 15px -7px rgba(0,0,0,0.2),
                  0px 24px 38px 3px rgba(0,0,0,0.14),
                  0px 9px 46px 8px rgba(0,0,0,0.12);
      max-width: 500px;
      width: 100%;
      max-height: 90vh;
      display: flex;
      flex-direction: column;
      margin: 32px;
      position: relative;
      transition: transform 0.3s ease, opacity 0.3s ease;
      transform: scale(0.9);
      opacity: 0;
    }
    
    .mui-modal-backdrop.open .mui-modal {
      transform: scale(1);
      opacity: 1;
    }
    
    .mui-modal-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 16px 24px;
      border-bottom: 1px solid rgba(0, 0, 0, 0.12);
    }
    
    .mui-modal-title {
      margin: 0;
      font-size: 1.25rem;
      font-weight: 500;
      color: rgba(0, 0, 0, 0.87);
    }
    
    .mui-modal-close {
      background: transparent;
      border: none;
      cursor: pointer;
      color: rgba(0, 0, 0, 0.54);
      padding: 8px;
      margin: -8px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    
    .mui-modal-close:hover {
      background-color: rgba(0, 0, 0, 0.04);
    }
    
    .mui-modal-content {
      padding: 16px 24px;
      overflow-y: auto;
    }
    
    .mui-modal-footer {
      display: flex;
      align-items: center;
      justify-content: flex-end;
      padding: 8px 24px;
      border-top: 1px solid rgba(0, 0, 0, 0.12);
    }
    
    .mui-modal-footer > button {
      margin-left: 8px;
    }
    
    .mui-modal-fullwidth {
      max-width: none;
      width: calc(100% - 64px);
    }
    
    .mui-modal-fullscreen {
      max-width: none;
      width: 100%;
      height: 100%;
      max-height: 100vh;
      margin: 0;
      border-radius: 0;
    }
    
    /* Material Icons for close button */
    .mui-modal-close-icon {
      width: 24px;
      height: 24px;
      position: relative;
    }
    
    .mui-modal-close-icon::before,
    .mui-modal-close-icon::after {
      content: '';
      position: absolute;
      width: 2px;
      height: 24px;
      background-color: currentColor;
      top: 0;
      left: 50%;
      transform: translateX(-50%);
    }
    
    .mui-modal-close-icon::before {
      transform: translateX(-50%) rotate(45deg);
    }
    
    .mui-modal-close-icon::after {
      transform: translateX(-50%) rotate(-45deg);
    }
  `;
  document.head.appendChild(styleEl);
});

// Store all created modals
const muiModals = {};

/**
 * Creates a Material-UI modal
 * 
 * @param {Object} options - Modal options
 * @param {string} options.id - Modal ID (required)
 * @param {string} options.title - Modal title
 * @param {string|HTMLElement} options.content - Modal content (string or HTML element)
 * @param {boolean} options.fullWidth - Whether the modal should be full width
 * @param {boolean} options.fullScreen - Whether the modal should be full screen
 * @param {Array} options.actions - Modal actions as an array of { text, variant, color, onClick }
 * @param {boolean} options.showCloseButton - Whether to show the close button in the header
 * @param {Function} options.onOpen - Callback when modal opens
 * @param {Function} options.onClose - Callback when modal closes
 * @returns {Object} - Modal control object with open(), close(), etc. methods
 */
function createMuiModal(options) {
  const {
    id,
    title = '',
    content = '',
    fullWidth = false,
    fullScreen = false,
    actions = [],
    showCloseButton = true,
    onOpen = null,
    onClose = null
  } = options;
  
  if (!id) {
    console.error('Modal ID is required');
    return null;
  }
  
  // Create modal elements
  const backdrop = document.createElement('div');
  backdrop.classList.add('mui-modal-backdrop');
  backdrop.id = `mui-modal-backdrop-${id}`;
  
  const modal = document.createElement('div');
  modal.classList.add('mui-modal');
  if (fullWidth) modal.classList.add('mui-modal-fullwidth');
  if (fullScreen) modal.classList.add('mui-modal-fullscreen');
  
  // Create modal header
  const header = document.createElement('div');
  header.classList.add('mui-modal-header');
  
  const titleEl = document.createElement('h2');
  titleEl.classList.add('mui-modal-title');
  titleEl.textContent = title;
  header.appendChild(titleEl);
  
  if (showCloseButton) {
    const closeButton = document.createElement('button');
    closeButton.classList.add('mui-modal-close');
    closeButton.setAttribute('aria-label', 'Close');
    closeButton.type = 'button';
    
    const closeIcon = document.createElement('span');
    closeIcon.classList.add('mui-modal-close-icon');
    closeButton.appendChild(closeIcon);
    
    closeButton.addEventListener('click', () => {
      closeMuiModal(id);
    });
    
    header.appendChild(closeButton);
  }
  
  modal.appendChild(header);
  
  // Create modal content
  const contentEl = document.createElement('div');
  contentEl.classList.add('mui-modal-content');
  
  if (typeof content === 'string') {
    contentEl.innerHTML = content;
  } else if (content instanceof HTMLElement) {
    contentEl.appendChild(content);
  }
  
  modal.appendChild(contentEl);
  
  // Create modal footer if there are actions
  if (actions.length > 0) {
    const footer = document.createElement('div');
    footer.classList.add('mui-modal-footer');
    
    actions.forEach(action => {
      // Use the createMuiButton function if available, otherwise fallback
      const button = typeof createMuiButton === 'function'
        ? createMuiButton({
            text: action.text,
            variant: action.variant || 'text',
            color: action.color || 'primary',
            onClick: action.onClick
          })
        : (() => {
            const btn = document.createElement('button');
            btn.textContent = action.text;
            btn.classList.add('mui-button', `mui-button-${action.variant || 'text'}`, `mui-button-${action.color || 'primary'}`);
            btn.addEventListener('click', action.onClick);
            return btn;
          })();
      
      footer.appendChild(button);
    });
    
    modal.appendChild(footer);
  }
  
  backdrop.appendChild(modal);
  document.body.appendChild(backdrop);
  
  // Click outside to close
  backdrop.addEventListener('click', (e) => {
    if (e.target === backdrop) {
      closeMuiModal(id);
    }
  });
  
  // ESC key to close
  const escKeyHandler = (e) => {
    if (e.key === 'Escape') {
      closeMuiModal(id);
    }
  };
  
  // Create modal control object
  const modalControl = {
    open: () => openMuiModal(id),
    close: () => closeMuiModal(id),
    setTitle: (newTitle) => {
      titleEl.textContent = newTitle;
    },
    setContent: (newContent) => {
      if (typeof newContent === 'string') {
        contentEl.innerHTML = newContent;
      } else if (newContent instanceof HTMLElement) {
        contentEl.innerHTML = '';
        contentEl.appendChild(newContent);
      }
    },
    getContentElement: () => contentEl
  };
  
  // Store modal control and elements
  muiModals[id] = {
    control: modalControl,
    elements: {
      backdrop,
      modal,
      header,
      title: titleEl,
      content: contentEl
    },
    options: {
      onOpen,
      onClose
    },
    handlers: {
      escKeyHandler
    }
  };
  
  return modalControl;
}

/**
 * Opens a Material-UI modal
 * 
 * @param {string} id - Modal ID
 */
function openMuiModal(id) {
  const modal = muiModals[id];
  if (!modal) {
    console.error(`Modal with ID "${id}" not found`);
    return;
  }
  
  modal.elements.backdrop.classList.add('open');
  document.addEventListener('keydown', modal.handlers.escKeyHandler);
  
  if (modal.options.onOpen) {
    modal.options.onOpen();
  }
  
  // Add lock to body
  document.body.style.overflow = 'hidden';
}

/**
 * Closes a Material-UI modal
 * 
 * @param {string} id - Modal ID
 */
function closeMuiModal(id) {
  const modal = muiModals[id];
  if (!modal) {
    console.error(`Modal with ID "${id}" not found`);
    return;
  }
  
  modal.elements.backdrop.classList.remove('open');
  document.removeEventListener('keydown', modal.handlers.escKeyHandler);
  
  if (modal.options.onClose) {
    modal.options.onClose();
  }
  
  // Remove lock from body
  document.body.style.overflow = '';
}

/**
 * Converts an existing modal to a Material-UI modal
 * 
 * @param {string} existingId - Existing modal ID
 * @param {Object} options - Additional options
 * @returns {Object} - Modal control object
 */
function convertToMuiModal(existingId, options = {}) {
  const existingModal = document.getElementById(existingId);
  if (!existingModal) {
    console.error(`Modal with ID "${existingId}" not found`);
    return null;
  }
  
  // Extract content from existing modal
  const content = existingModal.innerHTML;
  
  // Hide the existing modal
  existingModal.style.display = 'none';
  
  // Create a new MUI modal with the content
  return createMuiModal({
    id: `mui-${existingId}`,
    content,
    ...options
  });
} 