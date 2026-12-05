import { describe, expect, it } from 'vitest';
import { roleSwitch, switchesTo } from './role-switcher';

describe('roleSwitch', () => {
    it('shows nothing before the role choice', () => {
        expect(
            roleSwitch({ area: null, roles: [], addable: ['teacher'] }),
        ).toBeNull();
    });

    it('shows nothing for one role when no other is offered', () => {
        expect(
            roleSwitch({ area: 'teacher', roles: ['teacher'], addable: [] }),
        ).toBeNull();
    });

    it('offers the roles an account with one role can add', () => {
        expect(
            roleSwitch({
                area: 'parent',
                roles: ['parent'],
                addable: ['teacher', 'player'],
            }),
        ).toEqual({
            current: 'parent',
            held: ['parent'],
            addable: ['teacher', 'player'],
        });
    });

    it('lists the held roles in the order the server sent them', () => {
        expect(
            roleSwitch({
                area: 'player',
                roles: ['teacher', 'parent', 'player'],
                addable: [],
            }),
        ).toEqual({
            current: 'player',
            held: ['teacher', 'parent', 'player'],
            addable: [],
        });
    });

    it('never offers a role the account already holds', () => {
        expect(
            roleSwitch({
                area: 'teacher',
                roles: ['teacher', 'parent'],
                addable: ['parent', 'player'],
            })?.addable,
        ).toEqual(['player']);
    });

    it('does not change the lists it was given', () => {
        const roles = ['teacher', 'parent'] as const;
        const view = roleSwitch({ area: 'teacher', roles, addable: [] });

        view?.held.push('player');

        expect(roles).toEqual(['teacher', 'parent']);
    });
});

describe('switchesTo', () => {
    const view = {
        current: 'teacher',
        held: ['teacher', 'parent'],
        addable: ['player'],
    } as const;

    it('moves to another held role', () => {
        expect(
            switchesTo(
                { ...view, held: [...view.held], addable: [...view.addable] },
                'parent',
            ),
        ).toBe(true);
    });

    it('stays for the role in use and for a role the account lacks', () => {
        const copy = {
            ...view,
            held: [...view.held],
            addable: [...view.addable],
        };

        expect(switchesTo(copy, 'teacher')).toBe(false);
        expect(switchesTo(copy, 'player')).toBe(false);
    });
});
