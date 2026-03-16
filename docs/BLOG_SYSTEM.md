# Blog System Documentation

This document outlines how to use the blog system implemented in the Farmer to Fridge website.

## Table of Contents

1. [Overview](#overview)
2. [Blog Templates](#blog-templates)
3. [Adding a New Blog Post](#adding-a-new-blog-post)
4. [Tagging and Categorization](#tagging-and-categorization)
5. [Filtering System](#filtering-system)

## Overview

The Farmer to Fridge website has two blog sections:

1. **Farmer Blog**: Content related to farmers and suppliers
2. **Customer Blog**: Content for customers and end-users

Both blog systems use the same reusable components but with different content sources and styles.

## Blog Templates

The blog system uses several reusable components:

1. **post_list.twig**: Displays a grid of blog posts with filtering
2. **post_card.twig**: Displays a preview of a single blog post
3. **post_reader.twig**: Displays a full blog post with related posts
4. **filters.twig**: Provides filtering controls for blog posts

### How Templates Work Together

- **`farmer-blog/index.twig`** and **`customer-blog/index.twig`**: Use `post_list.twig` to display all blog posts
- **`farmer-blog/_entry.twig`** and **`customer-blog/_entry.twig`**: Use `post_reader.twig` to display individual blog posts
- **`_components/blog/post_list.twig`**: Uses `post_card.twig` to display each blog post in the list
- **`_components/blog/filters.twig`**: Is included in `post_list.twig` to provide filtering controls

## Adding a New Blog Post

To add a new blog post:

1. Log in to the Craft CMS control panel
2. Navigate to "Entries" > "Farmer Blog" or "Customer Blog"
3. Click "New Entry"
4. Fill in the following:
   - **Title**: Blog post title
   - **Slug**: URL-friendly version of the title (auto-generated)
   - **Status**: Set to "Live" to publish
   - **Post Date**: Date the post should be published
   - **Categories**: Select relevant categories
   - **Tags**: Add relevant tags (separated by commas)
   - **Featured Image**: Upload or select an image
   - **Content**: Write the blog post content using the rich text editor
5. Click "Save" to save as a draft or "Save and publish" to publish immediately

## Tagging and Categorization

### Categories

Categories are predefined and hierarchical. They are used for broad classification of blog posts.

#### Available Categories:

- Farming News
- Market Updates
- Recipes
- Behind the Scenes
- Tips & Advice
- Industry Insights

### Tags

Tags are flexible and can be created on-the-fly. They allow for more specific classification and cross-referencing of content.

## Filtering System

The blog filtering system allows users to find relevant content quickly:

### Filter Types

1. **Category Filter**: Filter posts by predefined categories
2. **Tag Filter**: Filter posts by specific tags
3. **Search Filter**: Full-text search across blog titles and content

### How It Works

- Filters are applied via URL parameters:
  - `?category=X`: Filter by category ID
  - `?tag=Y`: Filter by tag ID
  - `?search=Z`: Search for text Z

- The filter components use Alpine.js for interactive updates:
  - When a filter is selected, the page is automatically updated
  - The URL is updated to reflect the current filters
  - The filters persist between page loads

### Example Usage

```twig
{# Include filter component in a template #}
{% include '_components/blog/filters.twig' with {
    blogCategories: blogCategories,
    blogTags: blogTags,
    selectedCategory: craft.app.request.getQueryParam('category'),
    selectedTag: craft.app.request.getQueryParam('tag')
} %}
```

## Technical Implementation

The blog system is built on top of Craft CMS's entry system with:

- Two channel sections: `farmerBlog` and `customerBlog`
- Custom fields for categorization and media
- Twig templates for rendering
- Alpine.js for interactive filtering
- Craft's native caching for performance 