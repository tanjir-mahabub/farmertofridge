/** @type {import('tailwindcss').Config} */

const defaultTheme = require('tailwindcss/defaultTheme');

module.exports = {
  content: [
    "./templates/**/*.{html,twig,svg}",
    "./templates/_includes/component_styles.twig"
  ],
  theme: {
    extend: {
 
      zIndex: {
        '100': '100',
        '0': '0',
      },
      gap: {
        '21': '21rem',
      },
      colors: {
        green: {
          50: '#f0fdf4',
          100: '#dcfce7',
          200: '#bbf7d0',
          300: '#86efac',
          400: '#4ade80',
          500: '#22c55e',
          600: '#16a34a',
          700: '#15803d',
          800: '#166534',
          900: '#14532d',
          950: '#052e16',
          1000: '#14D178'
        },
        
      }
    },
    screens: {
      'xs': '475px',
      'bp1286': '1286px',
      ...defaultTheme.screens,
    },
    boxShadow: {
      'default': '0px 10px 15px -3px rgba(0,0,0,0.3)',
      'sm': '0 1px 2px 0 rgb(0 0 0 / 0.05)',
      'md': '0 4px 6px -1px rgb(0 0 0 / 0.1), 0 2px 4px -2px rgb(0 0 0 / 0.1)',
      'lg': '0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1)',
      'xl': '0 20px 25px -5px rgb(0 0 0 / 0.1), 0 8px 10px -6px rgb(0 0 0 / 0.1)',
      'none': 'none'
    }
  },
  plugins: [
    require('@tailwindcss/forms'),
    require('@tailwindcss/typography'),
  ],
  safelist: [],
};

