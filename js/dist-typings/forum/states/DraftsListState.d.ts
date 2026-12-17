import type Draft from '../models/Draft';
export default class DraftsListState {
    loading: boolean;
    loadingMore: boolean;
    hasNextPage: boolean;
    nextOffset: number;
    cache: any[];
    private openRequest;
    deleteDraft(draft: Draft): Promise<void>;
    scheduleDraft(draft: Draft): void;
    showComposer(draft: Draft): Promise<import("flarum/forum/states/ComposerState").default | undefined>;
    private loadDiscussions;
    private loadMissingDiscussions;
    load(): void;
    loadMore(): void;
}
