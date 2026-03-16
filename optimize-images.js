/**
 * Image Optimization Script for Farmer to Fridge
 * 
 * This script:
 * 1. Optimizes JPEG and PNG images using compression
 * 2. Generates WebP versions of images for modern browsers
 * 3. Creates responsive image sizes for better performance
 */

import fs from 'fs';
import path from 'path';
import { glob } from 'glob';
import sharp from 'sharp';
import imagemin from 'imagemin';
import imageminMozjpeg from 'imagemin-mozjpeg';
import imageminPngquant from 'imagemin-pngquant';
import imageminWebp from 'imagemin-webp';
import { fileURLToPath } from 'url';

// Get the directory name in ESM
const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

// Configuration
const config = {
  sourceDirs: ['web/assets/images', 'web/assets/uploads'],
  outputDir: 'web/assets/optimized',
  sizes: [320, 640, 960, 1280, 1920], // Responsive sizes in pixels
  jpegQuality: 80,
  pngQuality: [0.6, 0.8],
  webpQuality: 75
};

// Ensure output directories exist
function ensureDirExists(dirPath) {
  if (!fs.existsSync(dirPath)) {
    fs.mkdirSync(dirPath, { recursive: true });
    console.log(`Created directory: ${dirPath}`);
  }
}

// Process each source directory
async function processImages() {
  try {
    // Ensure main output directory exists
    ensureDirExists(config.outputDir);
    
    for (const sourceDir of config.sourceDirs) {
      if (!fs.existsSync(sourceDir)) {
        console.warn(`Source directory does not exist: ${sourceDir}`);
        continue;
      }
      
      // Get all image files from the source directory
      const files = await glob(`${sourceDir}/**/*.{jpg,jpeg,png}`);
      
      console.log(`Found ${files.length} images in ${sourceDir}`);
      
      for (const file of files) {
        await optimizeImage(file);
      }
    }
    
    console.log('Image optimization completed!');
  } catch (error) {
    console.error('Error processing images:', error);
  }
}

// Optimize a single image
async function optimizeImage(filePath) {
  try {
    const fileName = path.basename(filePath);
    const fileExt = path.extname(filePath).toLowerCase();
    const fileNameWithoutExt = path.basename(fileName, fileExt);
    const relativePath = path.relative(path.dirname(config.sourceDirs[0]), path.dirname(filePath));
    const outputPath = path.join(config.outputDir, relativePath);
    
    // Ensure output subdirectory exists
    ensureDirExists(outputPath);
    
    // Process original size image
    await compressImage(filePath, path.join(outputPath, fileName));
    
    // Generate WebP version
    await generateWebP(filePath, path.join(outputPath, `${fileNameWithoutExt}.webp`));
    
    // Generate responsive sizes
    for (const width of config.sizes) {
      const responsiveFileName = `${fileNameWithoutExt}-${width}${fileExt}`;
      const responsiveOutputPath = path.join(outputPath, responsiveFileName);
      
      await generateResponsiveImage(filePath, responsiveOutputPath, width);
      
      // Create WebP version of responsive image
      const responsiveWebpName = `${fileNameWithoutExt}-${width}.webp`;
      const responsiveWebpPath = path.join(outputPath, responsiveWebpName);
      
      await generateWebP(responsiveOutputPath, responsiveWebpPath);
    }
    
    console.log(`Optimized: ${fileName}`);
  } catch (error) {
    console.error(`Error optimizing ${filePath}:`, error);
  }
}

// Compress JPEG/PNG images
async function compressImage(inputPath, outputPath) {
  try {
    const fileExt = path.extname(inputPath).toLowerCase();
    let plugins = [];
    
    if (fileExt === '.jpg' || fileExt === '.jpeg') {
      plugins.push(imageminMozjpeg({ quality: config.jpegQuality }));
    } else if (fileExt === '.png') {
      plugins.push(imageminPngquant({ quality: config.pngQuality }));
    }
    
    await imagemin([inputPath], {
      destination: path.dirname(outputPath),
      plugins: plugins
    });
    
    return outputPath;
  } catch (error) {
    console.error(`Error compressing image ${inputPath}:`, error);
    // Fallback: copy original if compression fails
    fs.copyFileSync(inputPath, outputPath);
    return outputPath;
  }
}

// Generate WebP version
async function generateWebP(inputPath, outputPath) {
  try {
    await imagemin([inputPath], {
      destination: path.dirname(outputPath),
      plugins: [
        imageminWebp({ quality: config.webpQuality })
      ]
    });
    
    // Rename the output file to match the desired name
    const originalOutput = path.join(
      path.dirname(outputPath),
      `${path.basename(inputPath, path.extname(inputPath))}.webp`
    );
    
    if (originalOutput !== outputPath && fs.existsSync(originalOutput)) {
      fs.renameSync(originalOutput, outputPath);
    }
    
    return outputPath;
  } catch (error) {
    console.error(`Error generating WebP for ${inputPath}:`, error);
    return null;
  }
}

// Generate responsive image
async function generateResponsiveImage(inputPath, outputPath, width) {
  try {
    await sharp(inputPath)
      .resize(width)
      .toFile(outputPath);
      
    return outputPath;
  } catch (error) {
    console.error(`Error generating responsive image for ${inputPath}:`, error);
    return null;
  }
}

// Run the image optimization process
processImages(); 