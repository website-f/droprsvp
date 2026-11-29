import type { Auth } from '@/types/auth';
import type { Branding, FooterConfig, PublicNavItem } from '@/types/navigation';

declare module 'react' {
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            nav: PublicNavItem[];
            /** Links on the right of the slim strip above the header (Admin → Menu → Top bar). */
            topbar?: PublicNavItem[];
            footer: FooterConfig;
            /** Newest posts for the footer's "From the blog" column. */
            footerPosts: { title: string; slug: string }[];
            branding: Branding;
            [key: string]: unknown;
        };
    }
}
