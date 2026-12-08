import app from 'flarum/forum/app';
import ComposerState from 'flarum/forum/states/ComposerState';
import { jest } from '@jest/globals';
import addComposerIntegration from '../../../src/forum/addComposerIntegration';
import { bootForum, flushPromises, openReplyComposer } from '../../helpers';
import type Draft from '../../../src/forum/models/Draft';

beforeAll(() => {
  bootForum();
  addComposerIntegration();
  app.forum.pushAttributes({ canSaveDrafts: true });
});

afterEach(() => {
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

    await Promise.all([app.composer.close(), app.composer.confirmExit()]);
    await flushPromises();

    expect(confirm).toHaveBeenCalledTimes(1);
    expect(request).toHaveBeenCalledTimes(1);
  });

  it('does not autosave while the user is being asked whether to discard', async () => {
    const user = app.session.user!;
    user.pushAttributes({ preferences: { ...user.preferences(), draftAutosaveEnable: true, draftAutosaveInterval: 6 } });
    jest.useFakeTimers();
    jest.spyOn(app.composer, 'bodyMatches').mockReturnValue(true);
    const request = jest.spyOn(app, 'request').mockResolvedValue(undefined as any);
    jest.spyOn(app, 'confirm').mockReturnValue(new Promise(() => {}));
    await openWithDraft('Saved by autosave', '');
    app.composer.fields.content('Typed, then discarded');

    app.composer.close();
    jest.advanceTimersByTime(10000);

    expect(request).not.toHaveBeenCalled();
    jest.useRealTimers();
  });
});
