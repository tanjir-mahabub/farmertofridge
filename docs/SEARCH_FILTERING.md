# Search and Filtering System Documentation

This document outlines the search and filtering functionality implemented in the Farmer to Fridge website.

## Table of Contents

1. [Overview](#overview)
2. [Product Filtering](#product-filtering)
3. [Blog Filtering](#blog-filtering)
4. [Location-Based Filtering](#location-based-filtering)
5. [Technical Implementation](#technical-implementation)

## Overview

The Farmer to Fridge website implements a comprehensive search and filtering system to help users find:

1. Products based on various criteria
2. Blog content based on categories, tags, and keywords
3. Products available in specific delivery areas

## Product Filtering

### Available Filters

The product filtering system includes:

1. **Vendor/Farm Filter**: Filter products by the farm that produces them
2. **Category Filter**: Filter products by product categories
3. **Price Range Filter**: Filter products by price ranges
4. **Search Filter**: Search for products by keywords
5. **Sort Options**: Sort products by price, name, or date added

### How to Use Product Filters

The product filters are available on the `/shop/products` page. Users can:

1. Select a vendor/farm from the dropdown
2. Select a product category from the dropdown
3. Select a price range from the dropdown
4. Enter search terms in the search box
5. Select a sort option from the dropdown
6. Click "Apply Filters" to filter the products

### Implementation Details

The product filtering system:

- Uses URL parameters to maintain state
- Combines multiple filter criteria with AND logic
- Updates the page without a full reload
- Preserves location-based filtering when applying other filters

### Example URL with Filters

```
/shop/products?vendor=123&category=456&price=25-50&sort=price_asc&q=organic
```

## Blog Filtering

### Available Filters

The blog filtering system includes:

1. **Category Filter**: Filter blog posts by category
2. **Tag Filter**: Filter blog posts by tags
3. **Search Filter**: Search for blog posts by keywords

### How to Use Blog Filters

The blog filters are available on the blog index pages. Users can:

1. Select a category from the dropdown
2. Select a tag from the dropdown
3. Enter search terms in the search box

### Implementation Details

The blog filtering system:

- Uses Alpine.js for interactive updates
- Updates the URL parameters automatically
- Combines multiple filter criteria with AND logic
- Uses pagination for large result sets

### Example URL with Filters

```
/farmer-blog?category=123&tag=456&search=organic
```

## Location-Based Filtering

### How It Works

Location-based filtering allows users to:

1. Enter their suburb or postcode
2. See only products that can be delivered to their area
3. Maintain their location preference across the site

### Implementation Details

Location filtering:

- Checks the delivery area against available shipping methods
- Stores the user's location preference in cookies
- Shows a location search popup for new visitors
- Filters products based on delivery zones

## Technical Implementation

### For Developers

#### Adding a New Filter

To add a new filter type to the product filtering system:

1. Add a new parameter to the template query:

```twig
{% set newFilterParam = craft.app.request.getQueryParam('newFilter') %}

{% if newFilterParam %}
    {% set productsQuery = productsQuery.newFilterField(newFilterParam) %}
{% endif %}
```

2. Add the new filter UI to the product filter form:

```twig
<div>
    <label for="new-filter" class="block text-sm font-medium text-gray-700 mb-1">New Filter</label>
    <select id="new-filter" name="newFilter" x-model="newFilterValue" class="form-select w-full rounded border border-gray-300">
        <option value="">All Options</option>
        {% for option in options %}
            <option value="{{ option.id }}">{{ option.title }}</option>
        {% endfor %}
    </select>
</div>
```

#### Filter Implementation

The filtering system uses:

1. Craft CMS's Element Query system
2. Alpine.js for interactive frontend elements
3. URL parameters for state management
4. Responsive design for mobile and desktop use

## Best Practices

1. **Combine Filters Wisely**: When adding multiple filters, ensure they work together logically
2. **Optimize Queries**: Large datasets may require optimization of database queries
3. **Consider UX**: Provide clear feedback when filters are applied
4. **Maintain State**: Always preserve filter state in URL parameters for shareability
5. **Cache Results**: Use caching for frequently accessed filter combinations 