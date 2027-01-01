import { expect, it } from 'vite-plus/test';
import { buildFilterQuery } from './filterQuery';

it('trims filters and omits only blanks and the default state', () => {
    expect(
        buildFilterQuery({
            state: ' all ',
            type: 'all',
            node: ' ',
            days: 0,
            search: '  abc  ',
        }),
    ).toEqual({
        type: 'all',
        days: '0',
        search: 'abc',
    });
    expect(buildFilterQuery({ state: ' failed ' })).toEqual({
        state: 'failed',
    });
});
