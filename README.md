# Farmer to Fridge (F2F)

## Overview

The F2F (Farmer to Fridge) platform is a PHP application built on Craft CMS 4.x and Craft Commerce, which is built with the Yii2 framework.

It also uses:

- Twig for templating
- HTMX, AlpineJS & Cash for frontend
- TailwindCSS for CSS
- MJML for email templating

The platform is currently hosted on [DigitalOcean](https://digitalocean.com) via the [Cloudways](https://www.cloudways.com) platform.

## Local Development Setup

1. [Install Node.js](https://nodejs.org/en/download/)
2. [Install or update DDEV](https://ddev.readthedocs.io/en/stable/users/install/)
3. Run the setup script to install all dependencies and configure the testing environment:

    ```bash
    ./setup.sh
    ```

4. Start the DDEV environment:

    ```bash
    ddev start
    ```

5. Import the database from a dump file:

    ```bash
    # Download a fresh database dump from the CraftCMS admin panel
    # Then import it directly using ddev
    ddev import-db --file=dump.sql
    ```

6. Compile CSS files:

    ```bash
    npm run dev
    ```

7. Launch the site:

    ```sh
    ddev launch
    ```

    or run the following command to open the admin panel in a new tab:

    ```sh
    ddev launch admin
    ```

### Database Setup

To ensure your local development environment matches the staging site:

1. Login to the CraftCMS admin panel on the staging site
2. Go to Utilities > Database Backup
3. Create a new database backup
4. Download the backup file
5. Save it as `dump.sql` in your project root directory
6. Import the database using the command:

   ```bash
   ddev import-db --file=dump.sql
   ```

> **Important:** The workaround for MySQL 5.7.5+ when using CraftCMS 4.x.x is to remove "ONLY_FULL_GROUP_BY" and "STRICT_TRANS_TABLES" from `sql_mode` for proper functioning. This is already configured in the DDEV setup (see `.ddev/mysql/sql-mode.cnf`). If you're using a different environment, ensure this configuration is applied to avoid SQL query issues.

This approach ensures that your local environment has the exact same data and configuration as the staging site.

## Frontend Asset Management

The project uses a simple Node.js script to copy required vendor libraries from node_modules to the web-accessible directory:

- When you run `npm install`, the postinstall script automatically copies the vendor files to `web/webassets/vendor/`
- If you add new dependencies, you can update the `copy-assets.js` script and run `npm run copy-assets`

## jQuery to Cash DOM Migration

This project has completed a migration from jQuery to Cash DOM, Alpine.js, and HTMX for improved performance and maintainability.

## TailwindCSS Standardization

The project has implemented a standardized approach to TailwindCSS to improve consistency and maintainability:

- **Component Classes**: Common patterns have been extracted into reusable components in `web/webassets/components.css`
- **Style Guide**: A comprehensive style guide is available at `docs/styling/TAILWIND_STYLE_GUIDE.md`
- **Refactoring Plan**: The refactoring roadmap is documented in `docs/styling/TAILWIND_REFACTORING.md`

### Implementation Progress

The TailwindCSS standardization project is now complete! We've systematically refactored all templates to follow our standardized approach:

- ✅ Checkout Flow - All templates refactored with standardized components
- ✅ Cart Flow - Complete refactoring of all cart-related templates
- ✅ Customer Order Management - Order listing and details templates refactored 
- ✅ Product templates - Product display and shipping components standardized
- ✅ Authentication and Account Settings - Login, registration, and user profile templates
- ✅ Product Browsing - Product listing, product cards, and product details pages

A detailed summary of the refactoring work can be found in `docs/styling/REFACTORING_SUMMARY.md`.

### TailwindCSS Development Guidelines

When working with TailwindCSS in this project, follow these guidelines:

1. **Use Component Classes**: Prefer predefined component classes (like `btn-green`, `card`, `dashboard-section`) over repeated utility combinations
2. **Follow Spacing Standards**: Use consistent spacing (p-2, p-4, p-6, p-10) as defined in the style guide
3. **Maintain Text Hierarchy**: Use consistent text sizing for headings and body text
4. **Mobile-First**: Start with mobile layout and add responsive variants for larger screens
5. **Test Responsive Designs**: Ensure your changes look good on all device sizes

For new styling patterns, consider extending the component classes in `web/webassets/components.css` instead of creating new utility combinations.

### Migration Status

✅ **Migration Complete!** We've successfully migrated all key components from jQuery to modern alternatives:

- Core user flows (product browsing, checkout, order management)
- DataTables integration with jQuery shim
- CSV import functionality
- Customer messaging systems
- Form validation and submission
- AJAX requests replaced with Fetch API

For details on the migration process and implementation guidelines, see `JQUERY_MIGRATION.md`.

### Development Guidelines

When working on this project, please follow these guidelines:

1. **Use Cash DOM instead of jQuery** for DOM manipulation when possible
2. **Use native JavaScript methods** for simple operations:
   - `document.querySelector('#id')` instead of `$('#id')`
   - `document.getElementById('id').value = 'value'` instead of `$('#id').val('value')`
   - `element.addEventListener('click', function() {})` instead of `$(element).on('click', function() {})`

3. **Use the Fetch API** instead of `$.ajax()` for AJAX requests
4. **Use Alpine.js** for complex UI interactions and state management
5. **Use HTMX** for partial page updates and server interactions

### Testing Changes

When making changes to migrated files, be sure to test the following:

1. Form submissions work correctly
2. AJAX requests return expected responses
3. UI interactions maintain the same functionality
4. DataTables and other jQuery-dependent plugins continue to work properly

For any questions about the migration or development process, refer to the `JQUERY_MIGRATION.md` file or contact the project's technical lead.

## Testing

### Running PHPUnit Tests

```bash
npm test
```

### Running Cypress Tests

```bash
npm run cypress:open
```

## Frontend Technologies

- **Cash DOM**: A lightweight jQuery alternative for DOM manipulation
- **Alpine.js**: A minimal JavaScript framework for adding behavior to your markup
- **HTMX**: Allows you to access modern browser features directly from HTML
- **TailwindCSS**: A utility-first CSS framework

## UI Modernization

The UI has been modernized with the following improvements:

1. Replaced jQuery-based components with Cash DOM, Alpine.js, and HTMX
2. Improved responsive design for key workflows (Shop, Checkout, etc.)
3. Enhanced product images to link to product pages
4. Added "Cancel" button to vendor-side product editing
5. Improved mobile-friendliness of the "Shop Here" menu

## Recent Improvements

### Database Import Process

We've simplified the database import process for local development:

1. **Direct Database Import**: The local environment now uses direct database imports from staging
2. **No Seed Files**: Eliminated need for complex seed files and import scripts
3. **Exact Staging Parity**: Local environment matches staging exactly, including all content and configuration
4. **Simplified Setup**: Reduced the number of steps needed to get started with local development
5. **Real Data Development**: Work with real data rather than minimal seed data

This simplification makes it easier to onboard new developers and ensures consistent behavior between environments.

## Recent Updates

### Blog, Search, and Performance Sprint

We've made significant improvements to the website:

1. **Blog System**
   - Reusable blog templates for both farmer and customer blogs
   - Tagging and filtering systems with dynamic updates
   - Documentation: [Blog System Guide](docs/BLOG_SYSTEM.md)

2. **Search and Filtering**
   - Enhanced product filtering by vendor, category, price, and more
   - Improved search functionality across the site
   - Documentation: [Search & Filtering Guide](docs/SEARCH_FILTERING.md)

3. **Performance Optimization**
   - Image optimization with WebP support and responsive sizes
   - Script consolidation and minification
   - Enhanced caching and CDN integration
   - Documentation: [Performance Guide](docs/OPTIMIZATIONS.md)

### Development Tools

- Image optimization: `yarn optimize-images`
- Asset management: `yarn copy-assets`
