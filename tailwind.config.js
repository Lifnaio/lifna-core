import lifnaPreset from '@lifnaio/ui/tailwind/preset';

/** @type {import('tailwindcss').Config} */
export default {
    presets: [lifnaPreset],
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        // The npm copy of lifna-ui's components, so CI can build CSS without composer install.
        './node_modules/@lifnaio/ui/resources/views/**/*.blade.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.js',
        './app/**/*.php',
    ],
};
