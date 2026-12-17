import app from 'flarum/forum/app';
import Modal, { IInternalModalAttrs } from 'flarum/common/components/Modal';
import type Draft from '../models/Draft';

interface ReplyDraftPreviewAttrs extends IInternalModalAttrs {
  draft: Draft;
  discussionAvailable: boolean;
}

export default class ReplyDraftPreview extends Modal<ReplyDraftPreviewAttrs> {
  className() {
    return 'ReplyDraftPreview';
  }

  title() {
    return app.translator.trans('fof-drafts.forum.reply_draft_preview.title');
  }

  content() {
    const { draft, discussionAvailable } = this.attrs;
    return (
      <div className="Modal-body">
        <p>
          {app.translator.trans(
            discussionAvailable ? 'fof-drafts.forum.reply_draft_preview.cannot_reply' : 'fof-drafts.forum.reply_draft_preview.discussion_unavailable'
          )}
        </p>
        <label>
          {app.translator.trans('fof-drafts.forum.reply_draft_preview.content_label')}
          <textarea className="FormControl" rows={8} readonly value={draft.content()} />
        </label>
      </div>
    );
  }
}
