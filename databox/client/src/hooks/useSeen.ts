'use client';

import {useEffect, useRef, useState} from 'react';

/**
 * True once the element has come near the viewport (stays true), to load
 * what it shows only then; true at once where `IntersectionObserver` is
 * missing.
 */
export function useSeen<T extends Element>() {
    const ref = useRef<T>(null);
    const [seen, setSeen] = useState(false);

    useEffect(() => {
        const node = ref.current;
        if (seen || !node) {
            return;
        }
        if (typeof IntersectionObserver === 'undefined') {
            setSeen(true);

            return;
        }
        const observer = new IntersectionObserver(
            entries => {
                if (entries.some(e => e.isIntersecting)) {
                    setSeen(true);
                }
            },
            {rootMargin: '200px 0px'}
        );
        observer.observe(node);

        return () => observer.disconnect();
    }, [seen]);

    return [ref, seen] as const;
}
