# Performance Optimizations Guide

This document outlines the performance optimizations implemented in the Farmer to Fridge website.

## Table of Contents

1. [Image Optimization](#image-optimization)
2. [Caching Strategy](#caching-strategy)
3. [Asset Delivery & CDN](#asset-delivery--cdn)
4. [Script Consolidation](#script-consolidation)

## Image Optimization

We have implemented a comprehensive image optimization system that:

1. Compresses JPEG and PNG images for reduced file size
2. Generates WebP versions for modern browsers
3. Creates responsive image versions in various sizes

### How to Use

#### Running the Optimizer

To optimize all images in the system:

```bash
yarn optimize-images
```

This will process all images in the configured source directories and output optimized versions to `web/assets/optimized`.

#### Using Optimized Images in Templates

There are two ways to use optimized images in templates:

1. **Responsive Image Component**:

    ```twig
    {% include '_components/responsive_image.twig' with {
        src: '/path/to/image.jpg',
        alt: 'Description of image',
        class: 'optional-css-class',
        sizes: '(max-width: 768px) 100vw, 50vw'
    } %}
    ```

2. **Twig Function**:

    ```twig
    {# Get WebP version at specific size #}
    <img src="{{ optimizedImage('/path/to/image.jpg', 640, true) }}" alt="Description">

    {# Get original format optimized image #}
    <img src="{{ optimizedImage('/path/to/image.jpg', null, false) }}" alt="Description">
    ```

## Caching Strategy

We've implemented multiple layers of caching:

1. **Server-Side Template Caching**:
   - Twig templates use `{% cache %}` blocks for expensive operations
   - Common elements like header, footer, and blog templates are cached

2. **Browser Caching**:
   - `.htaccess` configuration sets appropriate cache headers
   - Images, fonts, CSS, and JS have optimal cache periods
   - Cache-Control headers are set for different asset types

3. **CDN Caching**:
   - Third-party CDNs are used for common libraries
   - Cache headers allow CDNs to cache content appropriately

## Asset Delivery & CDN

### CDN Integration

- Common libraries are loaded from public CDNs
- Cache headers are configured to work with CDNs
- WebP images are served automatically to supporting browsers

### Script Loading Optimization

- Deferred loading for non-critical scripts
- Async loading where appropriate
- Critical CSS is inlined in the head

## Script Consolidation

We've consolidated JavaScript files to reduce HTTP requests:

1. **consolidated.js**: Contains common functionality used across the site
2. **form-utils.js**: Contains form-related functionality
3. **alpine-components.js**: Contains Alpine.js components

### Best Practices

When adding new JavaScript:

1. Add module-specific code to the appropriate file
2. Use the consolidated files for shared functionality
3. Add async/defer attributes to non-critical scripts
4. Consider adding critical JS inline if needed for above-the-fold content

## Future Improvements

Future performance improvements could include:

1. Implementing HTTP/2 Server Push
2. Adding Service Worker for offline capability
3. Implementing Critical CSS extraction
4. Further code splitting for more granular loading 