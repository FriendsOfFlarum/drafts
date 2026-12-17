import app from 'flarum/forum/app';
import type Discussion from 'flarum/common/models/Discussion';
import ReplyDraftPreview from '../components/ReplyDraftPreview';
import type Draft from '../models/Draft';
import { adjustDraftCount } from '../utils/draftCount';

export default class DraftsListState {
  loading: boolean = false;
  loadingMore: boolean = false;
  hasNextPage: boolean = false;
  nextOffset: number = 0;
  cache: any[] = [];
  private openRequest = 0;

  async deleteDraft(draft: Draft) {
    // Autosave keeps running while the dialog is open, so decide now whether the composer holds anything else.
    const closeComposer = app.composer.draft?.id() === draft.id() && !app.composer.changed?.();

    const confirmed = await app.confirm({
      message: app.translator.trans('fof-drafts.forum.dropdown.alert'),
      confirmText: app.translator.trans('fof-drafts.forum.dropdown.delete_button'),
      danger: true,
    });

    if (!confirmed) return;

    this.loading = true;

    draft.delete().then(() => {
      adjustDraftCount(-1);
      // Later drafts each move up a place on the server, so the next page starts one earlier.
      this.nextOffset = Math.max(0, this.nextOffset - 1);

      if (closeComposer && app.composer.draft === draft && !app.composer.changed?.()) {
        app.composer.hide();
      }

      this.loading = false;
      m.redraw();
    });
  }

  scheduleDraft(draft: Draft) {
    if (!app.forum.attribute('canScheduleDrafts') || !app.forum.attribute('drafts.enableScheduledDrafts')) return;

    // Lazy load ScheduleDraftModal
    import('../components/ScheduleDraftModal').then((module) => {
      app.modal.show(module.default as any, { draft });
    });
  }

  async showComposer(draft: Draft) {
    if (this.loading) return;

    const request = ++this.openRequest;
    const type = draft.type();
    const discussionId = draft.discussionId();
    if (discussionId) {
      let discussion = app.store.getById<Discussion>('discussions', discussionId);
      if (!discussion?.canReply()) {
        try {
          const [freshDiscussion] = await this.loadDiscussions([discussionId]);
          discussion = freshDiscussion;
        } catch {
          return;
        }
      }

      if (request !== this.openRequest || !draft.exists) return;

      if (!discussion?.canReply()) {
        app.modal.show(ReplyDraftPreview, { draft, discussionAvailable: Boolean(discussion) });
        return;
      }
    }

    let componentClass: any;

    switch (type) {
      case 'privateDiscussion':
        try {
          componentClass = (await import('ext:fof/byobu/forum/pages/discussions/PrivateDiscussionComposer')).default;
        } catch (e) {
          console.error('Failed to load byobu composer:', e);
          return;
        }
        break;
      case 'reply':
        componentClass = (await import('flarum/forum/components/ReplyComposer')).default;
        break;
      default:
        componentClass = (await import('flarum/forum/components/DiscussionComposer')).default;
    }

    if (request !== this.openRequest || !draft.exists) return;

    const data = draft.compileData();

    if (!(await app.composer.load(componentClass, data))) return;

    // Once the composer is mounted, show() renders the body synchronously, and its oncreate records the keys it sends.
    Object.assign(app.composer.fields, data.fields);

    app.composer.show();

    return app.composer;
  }

  private loadDiscussions(ids: string[], background: boolean = false) {
    return app.store.find<Discussion[]>(
      'discussions',
      { filter: { id: ids.join(',') }, page: { limit: ids.length }, include: '' },
      undefined,
      background ? { errorHandler: () => {} } : undefined
    );
  }

  private async loadMissingDiscussions(drafts: Draft[]) {
    const ids = new Set<string>();
    for (const draft of drafts) {
      const id = draft.discussionId();
      if (id && !app.store.getById('discussions', id)) ids.add(id);
    }

    if (ids.size === 0) return;

    await this.loadDiscussions([...ids], true).catch(() => {});
  }

  load() {
    if (app.cache.draftsLoaded || this.loading) {
      return;
    }

    this.loading = true;
    m.redraw();

    app.store
      .find<Draft[]>('drafts')
      .then(
        async (drafts) => {
          // The badge count is derived from the server-side draftCount
          // attribute, which reflects the total number of drafts, so we
          // must not overwrite it with the number of drafts loaded here.
          const meta = drafts.payload?.meta?.page;
          this.nextOffset = (meta?.offset ?? 0) + (meta?.limit ?? drafts.length);
          this.hasNextPage = Boolean(drafts.payload?.links?.next);
          await this.loadMissingDiscussions(drafts);
          app.cache.draftsLoaded = true;
        },
        () => {}
      )
      .then(() => {
        this.loading = false;
        m.redraw();
      });
  }

  loadMore() {
    if (!app.cache.draftsLoaded || !this.hasNextPage || this.loadingMore) {
      return;
    }

    this.loadingMore = true;
    m.redraw();

    app.store
      .find<Draft[]>('drafts', { page: { offset: this.nextOffset, limit: 20 } })
      .then(
        async (drafts) => {
          const meta = drafts.payload?.meta?.page;
          this.nextOffset = meta?.offset != null ? meta.offset + (meta.limit ?? drafts.length) : this.nextOffset + drafts.length;
          this.hasNextPage = Boolean(drafts.payload?.links?.next);
          await this.loadMissingDiscussions(drafts);
        },
        () => {}
      )
      .then(() => {
        this.loadingMore = false;
        m.redraw();
      });
  }
}
