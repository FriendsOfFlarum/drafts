import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import mq from 'mithril-query';
import ReplyDraftPreview from '../../../src/forum/components/ReplyDraftPreview';
import DraftsList from '../../../src/forum/components/DraftsList';
import ReplyComposer from 'flarum/forum/components/ReplyComposer';
import type Draft from '../../../src/forum/models/Draft';
import DraftsListState from '../../../src/forum/states/DraftsListState';
import { bootForum, fakeDraftsApi, FakeIntersectionObserver, settle } from '../../helpers';

beforeAll(() => bootForum());

beforeEach(() => {
  app.cache.draftsLoaded = false;
  app.store.all('drafts').forEach((draft) => app.store.remove(draft));
  FakeIntersectionObserver.install();
});

afterEach(() => jest.restoreAllMocks());

describe('DraftsList pagination', () => {
  it('loads older drafts on scroll when the list is opened after the first page has loaded', async () => {
    fakeDraftsApi(45);
    const state = new DraftsListState();

    state.load();
    await settle({ redraw() {} });

    // e.g. the dropdown being closed and reopened: a fresh list over already-loaded state.
    const list = mq(DraftsList, { state });
    await settle(list);
    expect(list).toContainRaw('Draft 20');
    expect(list).not.toContainRaw('Draft 21');

    // Scrolled to the bottom; the next page then pushes the bottom back out of view.
    FakeIntersectionObserver.setInView(true);
    FakeIntersectionObserver.setInView(false);
    await settle(list);

    expect(list).toContainRaw('Draft 21');
    expect(list).toContainRaw('Draft 40');
    expect(list).not.toContainRaw('Draft 41');
  });

  it('keeps loading while the bottom of the list stays in view', async () => {
    fakeDraftsApi(45);
    const state = new DraftsListState();
    const list = mq(DraftsList, { state });

    state.load();
    await settle(list);

    // A tall viewport: each new page still leaves the bottom of the list visible.
    FakeIntersectionObserver.setInView(true);
    await settle(list);

    expect(list).toContainRaw('Draft 45');
  });

  it('does not skip a draft when loading the next page after deleting one', async () => {
    fakeDraftsApi(45);
    jest.spyOn(app, 'confirm').mockResolvedValue(true);
    const state = new DraftsListState();
    const list = mq(DraftsList, { state });

    state.load();
    await settle(list);

    state.deleteDraft(app.store.getById('drafts', '5')!);
    await settle(list);

    FakeIntersectionObserver.setInView(true);
    FakeIntersectionObserver.setInView(false);
    await settle(list);

    expect(list).not.toContainRaw('Draft 5');
    expect(list).toContainRaw('Draft 21');
  });

  it('does not look for older drafts after all drafts are deleted', async () => {
    const api = fakeDraftsApi(45);
    jest.spyOn(app, 'confirm').mockResolvedValue(true);
    const state = new DraftsListState();
    const list = mq(DraftsList, { state });

    state.load();
    await settle(list);

    list.click('.App-primaryControl button');
    await settle(list);

    // A draft saved from the composer afterwards brings the list back.
    app.store.pushPayload({ data: { type: 'drafts', id: '100', attributes: { title: 'Fresh draft', content: '', relationships: {}, extra: {} } } });
    FakeIntersectionObserver.setInView(true);
    await settle(list);

    const pageRequests = api.mock.calls.filter(([options]: any[]) => options.method === 'GET' && options.params?.page);
    expect(list).toContainRaw('Fresh draft');
    expect(pageRequests).toHaveLength(0);
  });
});

describe('reply drafts', () => {
  beforeEach(() => {
    app.store.all('discussions').forEach((discussion) => app.store.remove(discussion));
  });

  it.each(['initial load', 'retry on open', 'failed retry'])('handles the reply composer after %s', async (lookup) => {
    const discussion = { type: 'discussions', id: '42', attributes: { title: 'The original discussion', canReply: true } };
    const response = {
      data: [
        {
          type: 'drafts',
          id: '1',
          attributes: { content: 'Saved reply', relationships: { discussion: { data: { type: 'discussions', id: '42' } } } },
        },
      ],
    };

    let failuresRemaining = lookup === 'failed retry' ? 2 : lookup === 'retry on open' ? 1 : 0;
    jest.spyOn(app, 'request').mockImplementation(((options: any) => {
      if (options.url.endsWith('/drafts')) return Promise.resolve(response);
      if (failuresRemaining > 0) {
        failuresRemaining--;
        return Promise.reject(new Error('Discussion lookup failed'));
      }
      return Promise.resolve({ data: [discussion] });
    }) as any);
    const loadComposer = jest.spyOn(app.composer, 'load').mockResolvedValue(undefined);
    const state = new DraftsListState();
    const list = mq(DraftsList, { state });

    state.load();
    await settle(list);

    if (lookup === 'initial load') expect(list).toContainRaw('The original discussion');
    expect(app.store.getById<Draft>('drafts', '1')?.icon()).toBe('fas fa-reply');
    list.click('.Draft.draft--item');
    await settle(list);

    if (lookup === 'failed retry') {
      expect(loadComposer).not.toHaveBeenCalled();
      expect(list).toContainRaw('Saved reply');
      return;
    }

    expect(list).toContainRaw('The original discussion');
    expect(loadComposer).toHaveBeenCalledWith(
      ReplyComposer,
      expect.objectContaining({ originalContent: 'Saved reply', discussion: app.store.getById('discussions', '42') })
    );
  });

  it('loads each discussion once for the next page and keeps inaccessible replies out of the new discussion composer', async () => {
    const reply = (id: string, discussionId: string) => ({
      type: 'drafts',
      id,
      attributes: {
        content: 'Saved reply ' + id,
        relationships: { discussion: { data: { type: 'discussions', id: discussionId } } },
      },
    });
    const discussionResponse = { data: [{ type: 'discussions', id: '42', attributes: { title: 'An older discussion', canReply: false } }] };
    let finishLookup!: () => void;
    const pendingLookup = new Promise((resolve) => {
      finishLookup = () => resolve(discussionResponse);
    });
    const requests = jest.spyOn(app, 'request').mockImplementation(((options: any) => {
      if (options.method === 'DELETE') return Promise.resolve(undefined);
      if (!options.url.endsWith('/drafts')) {
        if (options.params.filter.id === '42') return Promise.resolve(discussionResponse);
        if (options.params.filter.id === '43') return Promise.resolve({ data: [] });
        return pendingLookup;
      }
      if (options.params?.page?.offset === 20) {
        return Promise.resolve({
          data: [reply('2', '42'), reply('3', '42'), reply('4', '43')],
          links: { next: '/api/drafts?page[offset]=23' },
        });
      }
      if (options.params?.page) return Promise.resolve({ data: [] });
      return Promise.resolve({
        data: [{ type: 'drafts', id: '1', attributes: { title: 'First page', content: 'A new discussion' } }],
        meta: { page: { offset: 0, limit: 20 } },
        links: { next: '/api/drafts?page[offset]=20' },
      });
    }) as any);
    const loadComposer = jest.spyOn(app.composer, 'load').mockResolvedValue(undefined);
    const showPreview = jest.spyOn(app.modal, 'show').mockResolvedValue(undefined);
    const state = new DraftsListState();
    const list = mq(DraftsList, { state });

    state.load();
    await settle(list);
    FakeIntersectionObserver.setInView(true);
    await settle(list);

    expect(requests).toHaveBeenCalledTimes(3);
    expect(requests).toHaveBeenLastCalledWith(expect.objectContaining({ params: expect.objectContaining({ filter: { id: '42,43' } }) }));

    jest.spyOn(app, 'confirm').mockResolvedValue(true);
    await state.deleteDraft(app.store.getById<Draft>('drafts', '3')!);
    await settle(list);
    finishLookup();
    await settle(list);
    expect(requests).toHaveBeenLastCalledWith(expect.objectContaining({ params: { page: { offset: 22, limit: 20 } } }));

    expect(list).toContainRaw('An older discussion');
    expect(list).toContainRaw('Saved reply 4');
    const unavailable = app.store.getById<Draft>('drafts', '4')!;
    await state.showComposer(unavailable);
    expect(showPreview).toHaveBeenLastCalledWith(ReplyDraftPreview, { draft: unavailable, discussionAvailable: false });

    const locked = app.store.getById<Draft>('drafts', '2')!;
    await state.showComposer(locked);
    expect(showPreview).toHaveBeenLastCalledWith(ReplyDraftPreview, { draft: locked, discussionAvailable: true });
    expect(loadComposer).not.toHaveBeenCalled();
  });
});
