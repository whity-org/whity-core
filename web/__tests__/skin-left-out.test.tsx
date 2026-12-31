/** A skin that is left out shows its reason to the installation's administrator (WHIT-2201). */
import { render, screen } from '@testing-library/react';
import { SkinPicker } from '@/components/skin/skin-picker';

it('names the skin, its plugin and what is wrong with it', () => {
  const skins = { current: '', installation: '', items: [], problems: [{ plugin: 'Orbit', skin: 'night', problem: 'version is missing. Add version.' }] };
  render(<SkinPicker skins={skins} scope="global" canWrite busy={false} onUse={() => {}} preview={() => null} />);

  expect(screen.getByRole('alert')).toHaveTextContent('The skin night from Orbit is left out');
  expect(screen.getByRole('alert')).toHaveTextContent('version is missing. Add version.');
});
