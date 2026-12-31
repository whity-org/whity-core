/**
 * WHIT-2301 (M.34, M.36, M.38): a person picks a pattern or uses a photo, and
 * every Avatar shows what people chose, asked for in one call.
 */
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { Avatar, PersonPictureProvider } from '@whity/ui/avatar';
import { PhotoCrop, insideCircle, type PhotoPlace } from '@whity/ui/photo-crop';
import { MyPictureSettings } from '@/components/settings/my-picture-settings';
import { PeoplePictures, PeoplePicturesProvider } from '@/lib/people-pictures';

const GET = jest.fn();
const PUT = jest.fn();
const addToast = jest.fn();
let user: { id: number; display_name: string } | null = { id: 7, display_name: 'Rana Haddad' };

jest.mock('@/lib/api/client', () => ({
  api: { GET: (...args: unknown[]) => GET(...args), PUT: (...args: unknown[]) => PUT(...args) },
}));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

const answer = (data: unknown) => ({ data: { data }, response: { ok: true, status: 200 } });

beforeEach(() => {
  jest.clearAllMocks();
  user = { id: 7, display_name: 'Rana Haddad' };
  GET.mockImplementation(async (path: string) => answer(path === '/api/v1/me/picture' ? { seed: null, photo: null } : []));
});

const drawing = (container: HTMLElement) => container.querySelector('svg[data-slot="avatar-pattern"]')?.innerHTML;

describe('the pictures people chose, on every Avatar', () => {
  it('asks nothing on a page nobody is signed in to', async () => {
    user = null;
    render(<PeoplePicturesProvider><Avatar name="Omar" personId={1} /></PeoplePicturesProvider>);
    await act(() => new Promise((done) => setTimeout(done, 60)));
    expect(GET).not.toHaveBeenCalled();
  });

  it('asks about everybody on the screen in one call, and shows a pattern and a photo', async () => {
    GET.mockResolvedValue(answer([{ id: 2, seed: 'own-abcdef', photo: null }, { id: 3, seed: null, photo: 'v1' }]));
    const { container } = render(
      <PeoplePicturesProvider>
        <Avatar name="Omar" personId={1} />
        <Avatar name="Sara" personId={2} />
        <Avatar name="Sara again" personId="2" />
        <Avatar name="Lina" personId={3} />
        <Avatar name="A customer" contactId={9} />
        <Avatar name="An agent" kind="agent" personId={4} />
      </PeoplePicturesProvider>
    );

    await waitFor(() => expect(container.querySelector('img')).toHaveAttribute('src', '/api/v1/people/3/picture?v=v1'));
    expect(GET).toHaveBeenCalledTimes(1);
    expect(GET).toHaveBeenCalledWith('/api/v1/people/pictures', { params: { query: { ids: '1,2,3' } } });
    const own = render(<Avatar name="" pattern="own-abcdef" />);
    expect(drawing(screen.getByRole('img', { name: 'Sara' }))).toBe(drawing(own.container));
  });

  it('shows the pattern again when a photo is gone', async () => {
    const store = new PeoplePictures();
    store.set('3', { seed: null, photo: 'v1' });
    const { container } = render(<PersonPictureProvider value={store}><Avatar name="Lina" personId={3} /></PersonPictureProvider>);

    fireEvent.error(container.querySelector('img') as HTMLImageElement);
    expect(drawing(container)).toBeDefined();
    act(() => store.set('3', { seed: null, photo: 'v2' }));
    expect(container.querySelector('img')).toHaveAttribute('src', '/api/v1/people/3/picture?v=v2');
  });
});

describe('My settings › Picture', () => {
  it('shuffles, saves the pattern, and goes back to the first one', async () => {
    PUT.mockImplementation(async (_: string, { body }: { body: { seed: string | null } }) => answer({ seed: body.seed, photo: null }));
    render(<PeoplePicturesProvider><MyPictureSettings /></PeoplePicturesProvider>);

    expect(await screen.findByRole('button', { name: 'Your first pattern' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getAllByRole('button', { pressed: false })).toHaveLength(5);
    expect(screen.queryByRole('button', { name: 'Save picture' })).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Shuffle' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save picture' }));
    await waitFor(() => expect(addToast).toHaveBeenCalledWith('Picture saved.', 'success'));
    expect(PUT).toHaveBeenCalledWith('/api/v1/me/picture', { body: { seed: expect.stringMatching(/^own-[a-z0-9]{10}$/) } });

    fireEvent.click(screen.getByRole('button', { name: 'Your first pattern' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save picture' }));
    await waitFor(() => expect(PUT).toHaveBeenLastCalledWith('/api/v1/me/picture', { body: { seed: null } }));
  });

  it('removes a photo', async () => {
    GET.mockImplementation(async (path: string) => answer(path === '/api/v1/me/picture' ? { seed: 'own-abcdef', photo: 'v1' } : []));
    PUT.mockResolvedValue(answer({ seed: 'own-abcdef', photo: null }));
    render(<PeoplePicturesProvider><MyPictureSettings /></PeoplePicturesProvider>);

    fireEvent.click(await screen.findByRole('button', { name: 'Remove photo' }));
    await waitFor(() => expect(PUT).toHaveBeenCalledWith('/api/v1/me/picture', { body: { photo: null } }));
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Remove photo' })).toBeNull());
    expect(screen.getByRole('button', { name: 'Use a photo' })).toBeInTheDocument();
  });
});

describe('placing a photo under the circle', () => {
  it('never leaves a part of the circle empty', () => {
    const wide = { width: 600, height: 400 };
    expect(insideCircle({ zoom: 1, x: 9, y: 9, turn: 0 }, wide)).toEqual({ zoom: 1, x: 0.25, y: 0, turn: 0 });
    expect(insideCircle({ zoom: 1, x: 9, y: 9, turn: 90 }, wide)).toEqual({ zoom: 1, x: 0, y: 0.25, turn: 90 });
    expect(insideCircle({ zoom: 9, x: 0, y: -9, turn: 0 }, wide)).toEqual({ zoom: 4, x: 0, y: -1.5, turn: 0 });
  });

  it('moves with the arrow keys and turns', () => {
    const image = new Image();
    image.src = '/photo.jpg';
    Object.defineProperty(image, 'naturalWidth', { value: 600 });
    Object.defineProperty(image, 'naturalHeight', { value: 400 });
    const onChange = jest.fn<void, [PhotoPlace]>();
    render(<PhotoCrop image={image} onChange={onChange} />);

    fireEvent.keyDown(screen.getByRole('group', { name: /arrow keys/ }), { key: 'ArrowRight' });
    expect(onChange).toHaveBeenLastCalledWith({ zoom: 1, x: 0.04, y: 0, turn: 0 });
    fireEvent.click(screen.getByRole('button', { name: 'Turn' }));
    expect(onChange).toHaveBeenLastCalledWith({ zoom: 1, x: 0, y: 0.04, turn: 90 });
    expect(screen.getByRole('slider', { name: 'Zoom' })).toBeInTheDocument();
  });
});
