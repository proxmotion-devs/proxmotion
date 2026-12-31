import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import UsageChart from '@/components/servers/UsageChart.vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { locale: 'en', timezone: 'UTC' } }),
}));

function chart(low: number, high: number, gapMs = 1000) {
    return mount(UsageChart, {
        props: {
            type: 'line',
            series: [{ key: 'value', label: 'Fan', color: 'series-1' }],
            points: [low, high].map((value, time) => ({
                time: time * 1000,
                values: { value },
            })),
            scale: { low, high },
            from: 0,
            to: 1000,
            gapMs,
            gaps: gapMs < 1000 ? [{ start: 0, end: 1000, labels: [] }] : [],
            format: (value) => `${value} rpm`,
            timeFormat: { timeStyle: 'short' },
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

it('uses the fan range and keeps labels outside the plot', () => {
    const wrapper = chart(5400, 5520);
    expect(wrapper.get('path').attributes('d')).toBe('M0.0,150.0L600.0,10.0');
    expect(wrapper.text()).toContain('5460 rpm');
    expect(wrapper.find('[data-test="usage-chart-top"]').exists()).toBe(false);
});

it.each([480, 0, -5])('centres a constant reading of %s', (value) => {
    const wrapper = chart(value, value);
    expect(wrapper.get('path').attributes('d')).toBe('M0.0,80.0L600.0,80.0');
    expect(wrapper.text().match(/rpm/g)).toHaveLength(1);
});

it('shows a gap instead of the nearest reading under the pointer', async () => {
    const wrapper = chart(12, 169, 500);
    expect(wrapper.text()).toContain('No measurements');
    const svg = wrapper.get('svg');
    vi.spyOn(svg.element, 'getBoundingClientRect').mockReturnValue(
        new DOMRect(0, 0, 600, 160),
    );
    await svg.trigger('pointermove', { clientX: 300 });
    expect(wrapper.get('[data-test="gap-tooltip"]').text()).toContain(
        'No measurements',
    );
    expect(wrapper.find('[data-test="usage-chart-tooltip"]').exists()).toBe(
        false,
    );
});
