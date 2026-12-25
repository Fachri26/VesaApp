// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';
import MoneyInput from '../../resources/js/Components/MoneyInput';

describe('MoneyInput', () => {
    it('menerima 1500000 dan menampilkan Rp 1.500.000 serta mengirim integer string', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();

        render(<MoneyInput id="nominal" onChange={onChange} />);
        const input = screen.getByRole('textbox') as HTMLInputElement;

        await user.type(input, '1500000');

        expect(input.value).toBe('Rp 1.500.000');
        expect(onChange).toHaveBeenLastCalledWith('1500000');
        expect(onChange.mock.calls.every(([value]) => typeof value === 'string' && /^\d+$/.test(value))).toBe(true);
    });

    it('menolak input desimal 12,5 dan 1.5', () => {
        const onChange = vi.fn();

        render(<MoneyInput id="nominal" onChange={onChange} />);
        const input = screen.getByRole('textbox') as HTMLInputElement;

        fireEvent.change(input, { target: { value: '12,5' } });
        expect(input.value).toBe('');
        expect(onChange).not.toHaveBeenCalled();

        fireEvent.change(input, { target: { value: '1.5' } });
        expect(input.value).toBe('');
        expect(onChange).not.toHaveBeenCalled();

        fireEvent.change(input, { target: { value: '1500000' } });
        expect(input.value).toBe('Rp 1.500.000');
        expect(onChange).toHaveBeenLastCalledWith('1500000');

        fireEvent.change(input, { target: { value: 'Rp 1.500,5' } });
        expect(input.value).toBe('Rp 1.500.000');
        expect(onChange).toHaveBeenCalledTimes(1);
    });

    it('mengabaikan huruf dan simbol saat diketik', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();

        render(<MoneyInput id="nominal" onChange={onChange} />);
        const input = screen.getByRole('textbox') as HTMLInputElement;

        await user.type(input, '12a.b5');

        expect(input.value).toBe('Rp 125');
        expect(onChange).toHaveBeenLastCalledWith('125');
    });

    it('mendukung mode terkontrol dengan nilai digit dan tetap mengirim string', () => {
        const onChange = vi.fn();

        function Harness() {
            const [value, setValue] = useState('375000');

            return (
                <MoneyInput
                    id="nominal"
                    value={value}
                    onChange={(digits) => {
                        onChange(digits);
                        setValue(digits);
                    }}
                />
            );
        }

        render(<Harness />);
        const input = screen.getByRole('textbox') as HTMLInputElement;

        expect(input.value).toBe('Rp 375.000');

        fireEvent.change(input, { target: { value: 'Rp 375.0000' } });
        expect(input.value).toBe('Rp 3.750.000');
        expect(onChange).toHaveBeenLastCalledWith('3750000');
    });
});
