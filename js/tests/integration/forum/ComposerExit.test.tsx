import app from 'flarum/forum/app';
import ComposerState from 'flarum/forum/states/ComposerState';
import ReplyComposer from 'flarum/forum/components/ReplyComposer';
import DraftsList from '../../../src/forum/components/DraftsList';
import DraftsListState from '../../../src/forum/states/DraftsListState';
import { jest } from '@jest/globals';
import addComposerIntegration from '../../../src/forum/addComposerIntegration';
import { bootForum, flushPromises, openReplyComposer } from '../../helpers';
import type Draft from '../../../src/forum/models/Draft';

beforeAll(() => {
  bootForum();
  addComposerIntegration();
  app.forum.pushAttributes({ canSaveDrafts: true });
});

let preferences: Record<string, unknown>;

beforeEach(() => (preferences = app.session.user!.preferences()));

afterEach(() => {
  app.session.user!.pushAttributes({ preferences });
  jest.useRealTimers();
  app.composer.hide();
  jest.restoreAllMocks();
});

async function openWithDraft(content: string, originalContent = content): Promise<Draft> {
  await openReplyComposer();

  // ComposerBody's oninit does this when the body renders; nothing renders here.
  app.composer.preventClosingWhen(() => app.composer.fields.content() !== originalContent, 'Core discard message');
  // show() mounts the composer into the page, which these tests don't have.
  app.composer.position = ComposerState.Position.NORMAL;

  const draft = app.store.pushPayload<Draft>({
    data: { type: 'drafts', id: '7', attributes: { title: '', content, relationships: {}, extra: {} } },
  });

  app.composer.draft = draft;
  app.composer.fields.content(content);

  return draft;
}

function answerConfirm(...answers: boolean[]) {
  return jest.spyOn(app, 'confirm').mockImplementation(() => Promise.resolve(answers.shift() ?? false));
}

describe('closing the composer with a draft', () => {
  it('closes without asking when autosave has already saved the changes', async () => {
    const confirm = answerConfirm();
    await openWithDraft('Saved by autosave', '');

    await app.composer.close();

    expect(confirm).not.toHaveBeenCalled();
    expect(app.composer.isVisible()).toBe(false);
  });

  it('asks with the draft message when there are unsaved changes, and stays open if kept', async () => {
    const confirm = answerConfirm(false);
    await openWithDraft('Saved by autosave', '');
    app.composer.fields.content('Saved by autosave, then more');

    await app.composer.close();

    expect(confirm).toHaveBeenCalledTimes(1);
    expect(confirm.mock.calls[0][0].message).toBe('fof-drafts.forum.composer.exit_alert');
    expect(app.composer.isVisible()).toBe(true);
  });

  it('offers to delete an empty draft, and deletes it when confirmed', async () => {
    const confirm = answerConfirm(true);
    const request = jest.spyOn(app, 'request').mockResolvedValue(undefined as any);
    await openWithDraft('');

    await app.composer.close();
    await flushPromises();

    expect(confirm).toHaveBeenCalledTimes(1);
    expect(confirm.mock.calls[0][0].message).toBe('fof-drafts.forum.composer.discard_empty_draft_alert');
    expect(confirm.mock.calls[0][0].cancelText).toBe('fof-drafts.forum.composer.keep_empty_draft_button');
    expect(request).toHaveBeenCalledWith(expect.objectContaining({ method: 'DELETE', url: expect.stringMatching(/\/drafts\/7$/) }));
    expect(app.composer.isVisible()).toBe(false);
  });

  it('keeps an empty draft when the user declines, and still closes', async () => {
    answerConfirm(false);
    const request = jest.spyOn(app, 'request').mockResolvedValue(undefined as any);
    await openWithDraft('');

    await app.composer.close();

    expect(request).not.toHaveBeenCalled();
    expect(app.composer.isVisible()).toBe(false);
  });

  it('asks once about an empty draft when a close and a load wait on the answer together', async () => {
    const confirm = answerConfirm(true);
    const request = jest.spyOn(app, 'request').mockResolvedValue(undefined as any);
    await openWithDraft('');

    await Promise.all([
      app.composer.close(),
      app.composer.load(() => Promise.resolve({ default: ReplyComposer }), { user: app.session.user, next: true }),
    ]);
    await flushPromises();

    expect(confirm).toHaveBeenCalledTimes(1);
    expect(request).toHaveBeenCalledTimes(1);
    expect(app.composer.body.attrs.next).toBe(true);
  });

  it('pauses autosave while the user is asked whether to discard, and resumes it if they keep writing', async () => {
    app.session.user!.pushAttributes({ preferences: { ...preferences, draftAutosaveEnable: true, draftAutosaveInterval: 6 } });
    jest.useFakeTimers();
    jest.spyOn(app.composer, 'bodyMatches').mockReturnValue(true);
    const request = jest.spyOn(app, 'request').mockResolvedValue({ data: { type: 'drafts', id: '7', attributes: {} } } as any);
    let answer!: (confirmed: boolean) => void;
    jest.spyOn(app, 'confirm').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    await openWithDraft('Saved by autosave', '');
    app.composer.fields.content('Typed, then discarded');

    const closed = app.composer.close();
    jest.advanceTimersByTime(10000);

    expect(request).not.toHaveBeenCalled();

    answer(false);
    await closed;
    jest.advanceTimersByTime(8000);

    expect(request).toHaveBeenCalledTimes(1);
  });

  it('pauses autosave while another dialog, such as deleting this draft, is open', async () => {
    app.session.user!.pushAttributes({ preferences: { ...preferences, draftAutosaveEnable: true, draftAutosaveInterval: 6 } });
    jest.useFakeTimers();
    jest.spyOn(app.composer, 'bodyMatches').mockReturnValue(true);
    const request = jest.spyOn(app, 'request').mockResolvedValue({ data: { type: 'drafts', id: '7', attributes: {} } } as any);
    const modalOpen = jest.spyOn(app.modal, 'isModalOpen').mockReturnValue(true);
    await openWithDraft('Saved by autosave', '');
    app.composer.fields.content('Typed while the dialog is open');

    jest.advanceTimersByTime(10000);
    expect(request).not.toHaveBeenCalled();

    modalOpen.mockReturnValue(false);
    jest.advanceTimersByTime(8000);
    expect(request).toHaveBeenCalledTimes(1);
  });
});

describe('leaving the page with a draft', () => {
  // ComposerBody's leave-page prompt asks hasUnsavedChanges().
  it('does not count changes autosave has already saved', async () => {
    await openWithDraft('Saved by autosave', '');
    await flushPromises();

    expect(app.composer.hasUnsavedChanges()).toBe(false);
  });

  it('counts changes autosave has not saved yet', async () => {
    await openWithDraft('Saved by autosave', '');
    await flushPromises();
    app.composer.fields.content('Saved by autosave, then more');

    expect(app.composer.hasUnsavedChanges()).toBe(true);
  });

  it('counts changes while their save is still in flight', async () => {
    jest.spyOn(app, 'request').mockReturnValue(new Promise(() => {}));
    await openWithDraft('Saved by autosave', '');
    await flushPromises();
    app.composer.fields.content('Saved by autosave, then more');

    app.composer.saveDraft!();

    expect(app.composer.changed!()).toBe(false);
    expect(app.composer.hasUnsavedChanges()).toBe(true);

    // The request never settles; don't leave the composer looking busy for later tests.
    app.composer.saving = false;
  });

  // A discussion composer: core counts any title as a change, and data() carries the title.
  async function openTitleOnlyDraft(title: string) {
    const draft = await openWithDraft('', '');
    await flushPromises();
    draft.pushAttributes({ title: 'Saved title' });
    app.composer.preventClosingWhen(() => !!title || !!app.composer.fields.content(), 'Core discard message');
    (app.composer as any).data = () => ({ title, content: app.composer.fields.content() });
  }

  it('does not count an unchanged title-only draft', async () => {
    await openTitleOnlyDraft('Saved title');

    expect(app.composer.hasUnsavedChanges()).toBe(false);
  });

  it('counts an edited title on a draft with no content', async () => {
    await openTitleOnlyDraft('Edited title');

    expect(app.composer.hasUnsavedChanges()).toBe(true);
  });

  it('counts content the user cleared from a draft', async () => {
    await openWithDraft('Saved by autosave', 'Saved by autosave');
    await flushPromises();
    app.composer.preventClosingWhen(() => true, 'Core discard message');
    app.composer.fields.content('');

    expect(app.composer.hasUnsavedChanges()).toBe(true);
  });

  it('counts everything once the draft has been deleted', async () => {
    const draft = await openWithDraft('Saved by autosave', '');
    await flushPromises();
    draft.exists = false;

    expect(app.composer.hasUnsavedChanges()).toBe(true);
  });
});

describe('deleting the open draft from the drafts list', () => {
  it('keeps the composer open when autosave saves new text while the user is asked', async () => {
    jest.spyOn(app, 'request').mockResolvedValue(undefined as any);
    const draft = await openWithDraft('Saved by autosave', '');
    await flushPromises();
    app.composer.fields.content('Saved by autosave, then more');
    jest.spyOn(app, 'confirm').mockImplementation(async () => {
      draft.pushAttributes({ content: 'Saved by autosave, then more' });
      return true;
    });

    await new DraftsListState().deleteDraft(draft);
    await flushPromises();

    expect(app.composer.isVisible()).toBe(true);
  });

  it('does not close a composer opened while the delete request was running', async () => {
    let deleted!: () => void;
    jest.spyOn(app, 'request').mockReturnValue(new Promise<any>((resolve) => (deleted = () => resolve(undefined))));
    jest.spyOn(app, 'confirm').mockResolvedValue(true);
    const draft = await openWithDraft('Saved by autosave', '');
    await flushPromises();

    const deleting = new DraftsListState().deleteDraft(draft);
    await flushPromises();
    app.composer.draft = null;
    app.composer.fields.content('');
    deleted();
    await deleting;
    await flushPromises();

    expect(app.composer.isVisible()).toBe(true);
  });
});

describe('deleting all drafts while one is open', () => {
  it('stops treating it as saved, without leaving autosave stuck', async () => {
    const request = jest.spyOn(app, 'request').mockResolvedValue(undefined as any);
    jest.spyOn(app, 'confirm').mockResolvedValue(true);
    await openWithDraft('Saved by autosave', '');
    await flushPromises();

    await DraftsList.prototype.deleteAll.call({ attrs: { state: new DraftsListState() } }, { currentTarget: document.createElement('div') } as any);
    await flushPromises();
    app.composer.fields.content('Saved by autosave, then more');
    app.composer.saveDraft!();

    expect(app.composer.hasUnsavedChanges()).toBe(true);
    expect(app.composer.saving).toBeFalsy();
    expect(request).toHaveBeenCalledTimes(1);
  });
});

describe('opening another draft from the drafts list', () => {
  it('leaves the open composer as it is when its changes are kept', async () => {
    answerConfirm(false);
    await openWithDraft('Saved by autosave', '');
    app.composer.fields.content('Saved by autosave, then more');
    jest.spyOn(app.composer, 'show').mockResolvedValue();
    const other = app.store.pushPayload<Draft>({
      data: { type: 'drafts', id: '8', attributes: { title: 'Other', content: 'Other', relationships: {}, extra: { poll: 'Other poll' } } },
    });

    await new DraftsListState().showComposer(other);

    expect((app.composer.fields as any).poll).toBeUndefined();
  });
});
