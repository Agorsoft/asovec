<script data-asovec-sidebar-accordion>
    (() => {
        if (window.asovecSidebarAccordionInstalled) {
            return;
        }

        window.asovecSidebarAccordionInstalled = true;

        // Only the main panel navigation, never the sub-navigation inside pages or clusters.
        const groupSelector = '.fi-sidebar-nav .fi-sidebar-group.fi-collapsible[data-group-label]';

        const getGroups = () => Array.from(document.querySelectorAll(groupSelector))
            .filter(({ dataset }) => dataset.groupLabel && !dataset.groupLabel.startsWith('sub_navigation_'));

        const getSidebar = () => {
            const sidebar = window.Alpine?.store?.('sidebar');

            return sidebar && typeof sidebar.groupIsCollapsed === 'function' ? sidebar : null;
        };

        // Preserve the collapsed state of groups outside the visible main navigation.
        const closeOtherGroups = (sidebar, groups, selected, expandSelected) => {
            const current = Array.isArray(sidebar.collapsedGroups) ? sidebar.collapsedGroups : [];
            const collapsed = new Set(current);

            for (const { dataset: { groupLabel } } of groups) {
                if (groupLabel !== selected) {
                    collapsed.add(groupLabel);
                } else if (expandSelected) {
                    collapsed.delete(groupLabel);
                }
            }

            const next = Array.from(collapsed);

            if (!Array.isArray(sidebar.collapsedGroups)
                || next.length !== current.length
                || next.some((label, index) => label !== current[index])) {
                sidebar.collapsedGroups = next;
            }
        };

        // On navigation, expand the active group (or close all on an ungrouped page).
        // Wait for the DOM and Alpine store, including navigation via Livewire.
        let scheduled = false;

        const synchronize = () => {
            if (scheduled) {
                return;
            }

            scheduled = true;

            window.requestAnimationFrame(() => {
                scheduled = false;

                const sidebar = getSidebar();
                const groups = getGroups();

                if (!sidebar || !groups.length) {
                    return;
                }

                const active = groups.find((group) => group.classList.contains('fi-active'));

                closeOtherGroups(sidebar, groups, active?.dataset.groupLabel ?? null, true);
            });
        };

        // Capture runs before Filament's native click (also for the chevron's
        // stop modifier). Close peers only when opening a group. Do not cancel
        // or duplicate the native toggle; closing the last group remains possible.
        document.addEventListener('click', (event) => {
            const header = event.target?.closest?.('.fi-sidebar-group-btn');
            const group = header?.closest(groupSelector);

            if (!group) {
                return;
            }

            const groups = getGroups();
            const sidebar = getSidebar();
            const label = group.dataset.groupLabel;

            if (!sidebar || !groups.includes(group) || !sidebar.groupIsCollapsed(label)) {
                return;
            }

            closeOtherGroups(sidebar, groups, label, false);
        }, true);

        document.addEventListener('alpine:initialized', synchronize);
        document.addEventListener('DOMContentLoaded', synchronize);
        document.addEventListener('livewire:navigated', synchronize);
        window.addEventListener('pageshow', synchronize);

        synchronize();
    })();
</script>
