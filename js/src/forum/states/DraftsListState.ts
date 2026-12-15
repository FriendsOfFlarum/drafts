import app from 'flarum/forum/app';
import type Draft from '../models/Draft';
import { adjustDraftCount } from '../utils/draftCount';

export default class DraftsListState {
  loading: boolean = false;
  loadingMore: boolean = false;
  hasNextPage: boolean = false;
  nextOffset: number = 0;
  cache: any[] = [];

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

  showComposer(draft: Draft): Promise<any> | undefined {
    if (this.loading) return;

    return new Promise(async (resolve) => {
      let componentClass: any;

      switch (draft.type()) {
        case 'privateDiscussion':
          // Use lazy loading for byobu extension
          try {
            const byobuModule = await import('ext:fof/byobu/forum/pages/discussions/PrivateDiscussionComposer');
            componentClass = byobuModule.default;
          } catch (e) {
            console.error('Failed to load byobu composer:', e);
            return;
          }
          break;
        case 'reply':
          // Lazy load ReplyComposer
          const replyModule = await import('flarum/forum/components/ReplyComposer');
          componentClass = replyModule.default;
          break;
        default:
          // Lazy load DiscussionComposer
          const discussionModule = await import('flarum/forum/components/DiscussionComposer');
          componentClass = discussionModule.default;
      }

      const data = draft.compileData();

      // Empty when the open composer's changes were kept.
      if (!(await app.composer.load(componentClass, data))) return resolve(undefined);

      // Once the composer is mounted, show() renders the body synchronously, and its oncreate records the keys it sends.
      Object.assign(app.composer.fields, data.fields);

      app.composer.show();

      return resolve(app.composer);
    });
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
        (drafts) => {
          app.cache.draftsLoaded = true;

          // The badge count is derived from the server-side draftCount
          // attribute, which reflects the total number of drafts, so we
          // must not overwrite it with the number of drafts loaded here.
          const meta = drafts.payload?.meta?.page;
          this.nextOffset = (meta?.offset ?? 0) + (meta?.limit ?? drafts.length);
          this.hasNextPage = Boolean(drafts.payload?.links?.next);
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
        (drafts) => {
          const meta = drafts.payload?.meta?.page;
          this.nextOffset = meta?.offset != null ? meta.offset + (meta.limit ?? drafts.length) : this.nextOffset + drafts.length;
          this.hasNextPage = Boolean(drafts.payload?.links?.next);
        },
        () => {}
      )
      .then(() => {
        this.loadingMore = false;
        m.redraw();
      });
  }
}
