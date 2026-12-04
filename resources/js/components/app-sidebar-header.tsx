import { AppearanceToggle } from '@/components/appearance-toggle';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { MessagesButton } from '@/components/chat/messages-button';
import { NotificationBell } from '@/components/notification-bell';
import { RegionSwitcher } from '@/components/region-switcher';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    return (
        <header className="flex h-16 shrink-0 items-center gap-2 border-b border-sidebar-border/50 px-6 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-4">
            <div className="flex items-center gap-2">
                <SidebarTrigger className="-ml-1" />
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <div className="ml-auto flex items-center gap-2">
                {/* The region, as on the public site — chosen here it stays on this page. */}
                <RegionSwitcher compact stay className="h-9 px-2 text-sm" />
                <MessagesButton />
                <NotificationBell />
                <AppearanceToggle />
            </div>
        </header>
    );
}
