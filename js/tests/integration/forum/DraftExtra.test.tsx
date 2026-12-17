import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import addComposerIntegration, { recordComposerKeys } from '../../../src/forum/addComposerIntegration';
import DraftsListState from '../../../src/forum/states/DraftsListState';
import { bootForum, flushPromises, openReplyComposer } from '../../helpers';

beforeAll(() => {
  bootForum();
  addComposerIntegration();
  app.forum.pushAttributes({ canSaveDrafts: true });
});

afterEach(() => {
  app.composer.hide();
  jest.restoreAllMocks();
});

const poll = { question: 'Best colour?', options: ['Red', 'Blue'] };

// A saved draft whose poll came back folded into `extra`, as the API returns it.
async function openDraftWithPoll(saved: boolean = true) {
  await openReplyComposer();

  const draft = app.store.pushPayload<any>({
    data: { type: 'drafts', id: '1', attributes: { content: 'Body', relationships: {}, extra: saved ? { poll } : {} } },
  });

  app.composer.draft = draft;
  app.composer.fields.content('Body');

  // What a composer extended by fof/polls sends, with the poll attached or removed.
  let withPoll = saved;
  (app.composer as any).data = () => (withPoll ? { content: app.composer.fields.content(), poll } : { content: app.composer.fields.content() });
  // The body's oncreate hook calls this; string-path extends don't attach here (see openReplyComposer).
  recordComposerKeys(app.composer);

  return {
    draft,
    addPoll: () => {
      withPoll = true;
    },
    removePoll: () => {
      withPoll = false;
    },
  };
}

// Mirrors DraftResource's fold of undeclared attributes over an explicit `extra`; DraftExtraAttributesTest covers the real one.
function fakeDraftsApi() {
  return jest.spyOn(app, 'request').mockImplementation(((options: any) => {
    const { extra, content, relationships, ...undeclared } = options.body.data.attributes;

    return Promise.resolve({
      data: { type: 'drafts', id: '1', attributes: { content, relationships: {}, extra: { ...extra, ...undeclared } } },
    });
  }) as any);
}

describe('undeclared composer attributes kept in extra', () => {
  it('sees an unchanged poll as unchanged, so autosave does not loop', async () => {
    await openDraftWithPoll();

    expect(app.composer.changed!()).toBe(false);
  });

  it('sees removing the poll as a change', async () => {
    const { removePoll } = await openDraftWithPoll();

    removePoll();

    expect(app.composer.changed!()).toBe(true);
  });

  it('clears the poll from extra when it is removed and the draft saved', async () => {
    const { draft, removePoll } = await openDraftWithPoll();
    const request = fakeDraftsApi();

    removePoll();
    app.composer.saveDraft!();
    await flushPromises();

    const sent = (request.mock.calls[0][0] as any).body.data.attributes;
    expect(sent.extra).toEqual({});
    expect(sent).not.toHaveProperty('poll');

    expect(draft.extra()).toEqual({});
    expect(app.composer.changed!()).toBe(false);
  });

  it('keeps the poll in extra when the draft is saved with it', async () => {
    const { draft } = await openDraftWithPoll();
    const request = fakeDraftsApi();

    app.composer.fields.content('Body edited');
    app.composer.saveDraft!();
    await flushPromises();

    const sent = (request.mock.calls[0][0] as any).body.data.attributes;
    expect(sent).toMatchObject({ extra: {}, poll });

    expect(draft.extra()).toEqual({ poll });
    expect(app.composer.changed!()).toBe(false);
  });

  it('sees re-adding a poll that was saved and then removed as a change', async () => {
    const { addPoll, removePoll } = await openDraftWithPoll();
    fakeDraftsApi();

    app.composer.fields.content('Body edited');
    app.composer.saveDraft!();
    await flushPromises();

    removePoll();
    app.composer.saveDraft!();
    await flushPromises();

    addPoll();

    expect(app.composer.changed!()).toBe(true);
  });

  it('still sees a poll added before a failed save as a change', async () => {
    const { addPoll } = await openDraftWithPoll(false);
    jest.spyOn(console, 'error').mockImplementation(() => {});
    jest.spyOn(app, 'request').mockImplementation((() => Promise.reject(new Error('offline'))) as any);

    addPoll();
    app.composer.saveDraft!();
    await flushPromises();

    expect(app.composer.changed!()).toBe(true);
  });

  it('ignores keys whose value is undefined, as they never reach the server', async () => {
    await openDraftWithPoll();
    (app.composer as any).data = () => ({ content: app.composer.fields.content(), poll: { ...poll, imageUrl: undefined } });

    expect(app.composer.changed!()).toBe(false);
  });

  it("keeps a stored key the composer never sent, such as a disabled extension's", async () => {
    await openReplyComposer();

    const draft = app.store.pushPayload<any>({
      data: { type: 'drafts', id: '1', attributes: { content: 'Body', relationships: {}, extra: { poll, legacy: 'kept' } } },
    });
    app.composer.draft = draft;
    app.composer.fields.content('Body');
    (app.composer as any).data = () => ({ content: app.composer.fields.content(), poll });

    expect(app.composer.changed!()).toBe(false);

    const request = fakeDraftsApi();
    app.composer.fields.content('Body edited');
    app.composer.saveDraft!();
    await flushPromises();

    expect((request.mock.calls[0][0] as any).body.data.attributes.extra).toEqual({ legacy: 'kept' });
    expect(draft.extra()).toEqual({ legacy: 'kept', poll });
  });

  it('compares a field another extension declares on DraftResource at the top level', async () => {
    await openReplyComposer();

    app.composer.draft = app.store.pushPayload<any>({
      data: { type: 'drafts', id: '1', attributes: { content: 'Body', relationships: {}, extra: {}, mood: 'calm' } },
    });
    app.composer.fields.content('Body');
    (app.composer as any).data = () => ({ content: app.composer.fields.content(), mood: 'calm' });

    expect(app.composer.changed!()).toBe(false);
  });

  it('sees a write-only field as saved once the draft is saved', async () => {
    await openReplyComposer();

    app.composer.draft = app.store.pushPayload<any>({
      data: { type: 'drafts', id: '1', attributes: { content: 'Body', relationships: {}, extra: {} } },
    });
    app.composer.fields.content('Body');
    (app.composer as any).data = () => ({ content: app.composer.fields.content(), note: 'For the moderators' });
    // Declared, so not folded into `extra`, and never serialized.
    jest.spyOn(app, 'request').mockImplementation(((options: any) => {
      const { note, ...attributes } = options.body.data.attributes;

      return Promise.resolve({ data: { type: 'drafts', id: '1', attributes: { ...attributes, relationships: {} } } });
    }) as any);

    expect(app.composer.changed!()).toBe(true);

    app.composer.saveDraft!();
    await flushPromises();

    expect(app.composer.changed!()).toBe(false);
  });

  it('sees false and 0 as values', async () => {
    await openDraftWithPoll(false);

    (app.composer as any).data = () => ({ content: app.composer.fields.content(), flag: false });
    expect(app.composer.changed!()).toBe(true);

    (app.composer as any).data = () => ({ content: app.composer.fields.content(), count: 0 });
    expect(app.composer.changed!()).toBe(true);
  });

  it('keeps attributes a save did not send', async () => {
    const { draft } = await openDraftWithPoll();
    draft.pushAttributes({ scheduledFor: '2030-01-01T00:00:00+00:00' });
    fakeDraftsApi();

    app.composer.fields.content('Body edited');
    app.composer.saveDraft!();
    await flushPromises();

    expect(draft.attribute('scheduledFor')).toBe('2030-01-01T00:00:00+00:00');
  });

  it('keeps an attribute set while a failed save was in flight', async () => {
    const { draft } = await openDraftWithPoll();
    jest.spyOn(console, 'error').mockImplementation(() => {});
    jest.spyOn(app, 'request').mockImplementation((() => {
      draft.pushAttributes({ scheduledFor: '2030-01-01T00:00:00+00:00' });
      return Promise.reject(new Error('offline'));
    }) as any);

    app.composer.fields.content('Body edited');
    app.composer.saveDraft!();
    await flushPromises();

    expect(draft.attribute('scheduledFor')).toBe('2030-01-01T00:00:00+00:00');
  });

  it('sees removing the poll as a change in a draft opened into a mounted composer', async () => {
    const discussion = app.store.pushPayload<any>({ data: { type: 'discussions', id: '1', attributes: { title: 'A discussion', canReply: true } } });
    const draft = app.store.pushPayload<any>({
      data: {
        type: 'drafts',
        id: '1',
        attributes: { content: 'Body', relationships: { discussion: { data: { type: 'discussions', id: discussion.id() } } }, extra: { poll } },
      },
    });

    // A mounted composer renders the body inside show(): its oninit and oncreate hooks run before show() returns.
    jest.spyOn(app.composer, 'show').mockImplementation(async () => {
      app.composer.draft = app.composer.body.attrs.draft;
      recordComposerKeys(app.composer);
    });
    // What fof/polls sends: the poll the body holds in the composer's fields.
    (app.composer as any).data = () => {
      const fields = app.composer.fields as any;
      return fields.poll ? { content: fields.content(), poll: fields.poll } : { content: fields.content() };
    };

    await new DraftsListState().showComposer(draft);
    expect(app.composer.draft).toBe(draft);
    expect(app.composer.fields.poll).toEqual(poll);
    app.composer.fields.content('Body');
    delete (app.composer.fields as any).poll;

    expect(app.composer.changed!()).toBe(true);
  });

  it('sees a stored false as unchanged, and its removal as a change that clears it', async () => {
    await openReplyComposer();

    const draft = app.store.pushPayload<any>({
      data: { type: 'drafts', id: '1', attributes: { content: 'Body', relationships: {}, extra: { flag: false } } },
    });
    app.composer.draft = draft;
    app.composer.fields.content('Body');
    let withFlag = true;
    (app.composer as any).data = () =>
      withFlag ? { content: app.composer.fields.content(), flag: false } : { content: app.composer.fields.content() };
    recordComposerKeys(app.composer);

    expect(app.composer.changed!()).toBe(false);

    withFlag = false;
    expect(app.composer.changed!()).toBe(true);

    const request = fakeDraftsApi();
    app.composer.saveDraft!();
    await flushPromises();

    expect((request.mock.calls[0][0] as any).body.data.attributes.extra).toEqual({});
    expect(draft.extra()).toEqual({});
  });
});
