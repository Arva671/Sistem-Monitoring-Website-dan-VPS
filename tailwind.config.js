import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
  content: [
    './resources/**/*.blade.php',
    './resources/**/*.js',
    './app/**/*.php',
  ],
  theme: {
    extend: {
      fontFamily: {
        sans: ['Inter', 'system-ui', '-apple-system', 'sans-serif'],
        mono: ['"JetBrains Mono"', 'ui-monospace', 'SFMono-Regular', 'monospace'],
      },
      colors: {
        brand: {
          DEFAULT: '#0F5C66',
          deep: '#0A4850',
          tint: '#EBF8F7',
        },
        turquoise: '#3EC1BD',
        gold: '#F8B616',
        vermilion: '#EC4D25',
        ok: '#156958',
        canvas: '#F5F8F8',
        ink: '#172A2D',
        body: '#345054',
        muted: '#52696D',
        line: {
          DEFAULT: '#DCE7E7',
          soft: '#E9EFEF',
        },
      },
    },
  },
  plugins: [
    forms({
      strategy: 'class',
    }),
  ],
};
