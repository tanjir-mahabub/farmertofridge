import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

// Ensure target directory exists
const assetsDir = path.join(__dirname, 'web', 'webassets', 'vendor');
if (!fs.existsSync(assetsDir)) {
  fs.mkdirSync(assetsDir, { recursive: true });
}

// Files to copy
const filesToCopy = [
  {
    src: path.join(__dirname, 'node_modules', 'cash-dom', 'dist', 'cash.min.js'),
    dest: path.join(assetsDir, 'cash.min.js')
  },
  {
    src: path.join(__dirname, 'node_modules', 'htmx.org', 'dist', 'htmx.min.js'),
    dest: path.join(assetsDir, 'htmx.min.js')
  },
  {
    src: path.join(__dirname, 'node_modules', 'sweetalert2', 'dist', 'sweetalert2.min.js'),
    dest: path.join(assetsDir, 'sweetalert2.min.js')
  },
  {
    src: path.join(__dirname, 'node_modules', 'sweetalert2', 'dist', 'sweetalert2.min.css'),
    dest: path.join(assetsDir, 'sweetalert2.min.css')
  },
  {
    src: path.join(__dirname, 'node_modules', 'flatpickr', 'dist', 'flatpickr.min.js'),
    dest: path.join(assetsDir, 'flatpickr.min.js')
  },
  {
    src: path.join(__dirname, 'node_modules', 'flatpickr', 'dist', 'flatpickr.min.css'),
    dest: path.join(assetsDir, 'flatpickr.min.css')
  },
  {
    src: path.join(__dirname, 'node_modules', 'awesomplete', 'awesomplete.min.js'),
    dest: path.join(assetsDir, 'awesomplete.min.js')
  },
  {
    src: path.join(__dirname, 'node_modules', 'awesomplete', 'awesomplete.css'),
    dest: path.join(assetsDir, 'awesomplete.css')
  },
  {
    src: path.join(__dirname, 'node_modules', 'driver.js', 'dist', 'driver.js.iife.js'),
    dest: path.join(assetsDir, 'driver.min.js')
  },
  {
    src: path.join(__dirname, 'node_modules', 'driver.js', 'dist', 'driver.css'),
    dest: path.join(assetsDir, 'driver.css')
  },
  {
    src: path.join(__dirname, 'web', 'webassets', 'form-utils.js'),
    dest: path.join(assetsDir, 'form-utils.js')
  }
];

// Copy each file
filesToCopy.forEach(file => {
  try {
    const data = fs.readFileSync(file.src);
    fs.writeFileSync(file.dest, data);
    console.log(`Copied ${file.src} to ${file.dest}`);
  } catch (err) {
    console.error(`Error copying ${file.src}: ${err.message}`);
  }
});

console.log('Asset copying complete!'); 