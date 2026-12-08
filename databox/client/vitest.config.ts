import {defineConfig} from 'vitest/config';
import path from 'node:path';

export default defineConfig({
    esbuild: {jsx: 'automatic'},
    test: {
        globals: true,
        // jsdom costs about half a second per file: only the component tests
        // (*.test.tsx) get it by default, a *.test.ts that needs the DOM opts
        // in with a `// @vitest-environment jsdom` docblock.
        projects: [
            {
                extends: true,
                test: {
                    name: 'node',
                    environment: 'node',
                    include: ['src/**/*.test.ts'],
                },
            },
            {
                extends: true,
                test: {
                    name: 'jsdom',
                    environment: 'jsdom',
                    include: ['src/**/*.test.tsx'],
                },
            },
        ],
    },
    resolve: {
        alias: {
            '@': path.resolve(__dirname, './src'),
            'server-only': path.resolve(__dirname, './src/test/server-only.ts'),
        },
    },
});
