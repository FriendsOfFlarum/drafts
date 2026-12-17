import Modal, { IInternalModalAttrs } from 'flarum/common/components/Modal';
import type Draft from '../models/Draft';
interface ReplyDraftPreviewAttrs extends IInternalModalAttrs {
    draft: Draft;
    discussionAvailable: boolean;
}
export default class ReplyDraftPreview extends Modal<ReplyDraftPreviewAttrs> {
    className(): string;
    title(): string | any[];
    content(): JSX.Element;
}
export {};
