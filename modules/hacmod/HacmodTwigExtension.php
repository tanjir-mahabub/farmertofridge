<?php

namespace modules\hacmod;

use Craft;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class HacmodTwigExtension extends AbstractExtension
{
    /**
     * @return TwigFunction[]
     */
    public function getFunctions()
    {
        return [
            new TwigFunction('optimizedImage', [$this, 'getOptimizedImage']),
        ];
    }
    
    /**
     * Get optimized image URL
     * 
     * @param string $src Original image source
     * @param int $width Desired width (one of 320, 640, 960, 1280, 1920)
     * @param bool $webp Whether to return WebP version
     * @return string Optimized image URL
     */
    public function getOptimizedImage($src, $width = null, $webp = true)
    {
        // Get file information
        $dirname = dirname($src);
        $basename = pathinfo($src, PATHINFO_FILENAME);
        $extension = pathinfo($src, PATHINFO_EXTENSION);
        
        // Base path for optimized images
        $optimizedBase = '/assets/optimized' . str_replace('/assets', '', $dirname);
        
        // Determine image format
        $format = $webp ? 'webp' : $extension;
        
        // If width is specified, use responsive image
        if ($width && in_array($width, [320, 640, 960, 1280, 1920])) {
            return "{$optimizedBase}/{$basename}-{$width}.{$format}";
        }
        
        // Default to original format but optimized
        return "{$optimizedBase}/{$basename}.{$format}";
    }
} 