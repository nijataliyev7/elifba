import type { Role } from '@/types';

/** What the header's role switcher reads of the shared `auth` prop. */
export type RoleSwitchSource = {
    /** The area whose navigation the page shows; null before the role choice. */
    area: Role | null;
    /** The roles the account holds. */
    roles: readonly Role[];
    /** The roles this instance offers that the account lacks. */
    addable: readonly Role[];
};

/** What the switcher draws: the role in use, the roles to move between, the roles to add. */
export type RoleSwitch = {
    current: Role;
    held: Role[];
    addable: Role[];
};

/**
 * What the header's role switcher shows (docs/frontend.md §1, architecture
 * §1 "Accounts and roles"), or null for no switcher: before the role
 * choice, and for an account with one role on an instance that offers no
 * other — nothing to move to, nothing to add. The lists keep the server's
 * order (the roles' own), and a role is never in both: the server sends as
 * addable only what the account lacks.
 */
export function roleSwitch(auth: RoleSwitchSource): RoleSwitch | null {
    if (auth.area === null) {
        return null;
    }

    const held = [...auth.roles];
    const addable = auth.addable.filter((role) => !held.includes(role));

    if (held.length < 2 && addable.length === 0) {
        return null;
    }

    return { current: auth.area, held, addable };
}

/** Whether choosing `role` moves the account: every held role but the one in use. */
export function switchesTo(view: RoleSwitch, role: Role): boolean {
    return role !== view.current && view.held.includes(role);
}
