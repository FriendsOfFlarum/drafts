import { extend, override } from 'flarum/common/extend';
import type Mithril from 'mithril';
import Stream from 'flarum/common/utils/Stream';
import Button from 'flarum/common/components/Button';
import ComposerState from 'flarum/forum/states/ComposerState';
import app from 'flarum/forum/app';
import haptic from 'flarum/common/utils/haptic';
import deepEqual from './utils/deepEqual';
import { adjustDraftCount } from './utils/draftCount';
import fillRelationship from './utils/fillRelationship';
import type Draft from './models/Draft';

// As the API receives it: keys whose value is undefined don't survive JSON. Only absent reads as empty.
const onTheWire = (value: any): any => JSON.parse(JSON.stringify(value ?? '')) ?? '';

// Only keys the composer has sent since it opened can have been removed from the draft.
const composerKeys = (composer: ComposerState): Set<string> => (composer.draftDataKeys ??= new Set());

// Runs once every extension has set up the body, so a stored key the composer sends from the start counts.
export function recordComposerKeys(composer: ComposerState): void {
  Object.keys(composer.data?.() || {}).forEach((key) => composerKeys(composer).add(key));
}

// Model.save() merges what it sends into the draft, and neither the response nor a failed save's rollback
// removes the undeclared keys the server keeps in `extra` instead. Left there, they compare as stale values.
const dropKeys = (draft: Draft, sent: Record<string, any>, stale: (key: string) => boolean): void => {
  Object.keys(sent)
    .filter(stale)
    .forEach((key) => delete draft.data.attributes?.[key]);
};

export default function () {
  // Add changed() method to ComposerState
  ComposerState.prototype['changed'] = function (this: ComposerState): boolean {
    if (!this.body || !this.data) return false;

    const currentData = this.data();
    const draft = this.draft;

    const fields = Object.keys(currentData).filter((fieldName: string) => fieldName !== 'relationships');

    if (!fields || fields.length === 0) {
      return false;
    }

    // If there's no content, we don't want to save this draft
    // regardless of whether other attributes have changed.
    if (!this.fields.content()) {
      return false;
    }

    const getData = (fieldKey: string): any => onTheWire(fieldKey === 'content' ? this.fields.content() : currentData[fieldKey]);

    const draftAttributes: Record<string, any> = draft?.data?.attributes || {};
    const draftExtra: Record<string, any> = draftAttributes.extra || {};
    // Undeclared keys come back in `extra`, fields DraftResource declares at the top level.
    const getDraftData = (fieldKey: string): any => (fieldKey in draftExtra ? draftExtra[fieldKey] : draftAttributes[fieldKey]) ?? '';

    for (const field of fields) {
      const fieldValue = getData(field);
      const draftFieldValue = getDraftData(field);

      if ((!draft && fieldValue) || (draft && !deepEqual(fieldValue, draftFieldValue))) {
        return true;
      }
    }

    if (Object.keys(draftExtra).some((key) => composerKeys(this).has(key) && !(key in currentData) && getDraftData(key) !== '')) {
      return true;
    }

    // Check if relationships exist and need comparison
    if (!currentData.relationships && (!draft || !draft.relationships())) {
      return false;
    }

    // If only data has relationships but no draft exists, consider it changed
    if (currentData.relationships && !draft) {
      return true;
    }

    // If no relationships in data, no changes to check
    if (!currentData.relationships) {
      return false;
    }

    const relationships = Object.keys(currentData.relationships);

    const equalRelationships = (composerData: any, draftModel: any, relName: string): boolean => {
      if (
        (!composerData.relationships[relName] || !composerData.relationships[relName].length) &&
        (!(relName in draftModel.relationships()) || !draftModel.relationships()[relName].data?.length)
      ) {
        return true;
      } else if (
        !(relName in draftModel.relationships()) ||
        composerData.relationships[relName].length !== draftModel.relationships()[relName].data?.length
      ) {
        return false;
      }

      const getId = (relItem: any): string => (relItem ? (typeof relItem.id === 'function' ? relItem.id() : relItem.id) || '' : '');

      const dataIds = fillRelationship(composerData.relationships[relName], getId);
      const draftIds = fillRelationship(draftModel.relationships()[relName].data, getId);

      const dataIdsArray: string[] = (Array.isArray(dataIds) ? dataIds : dataIds ? [dataIds] : []).filter(Boolean);
      const draftIdsArray: string[] = (Array.isArray(draftIds) ? draftIds : draftIds ? [draftIds] : []).filter(Boolean);

      return !dataIdsArray.some((id: string, i: number) => id !== draftIdsArray[i]);
    };

    for (const relationship of relationships) {
      if (!draft) {
        if (currentData.relationships[relationship]) {
          return true;
        }
      } else {
        if (!equalRelationships(currentData, draft, relationship)) {
          return true;
        }
      }
    }

    return false;
  };

  // Add saveDraft() method to ComposerState
  ComposerState.prototype['saveDraft'] = function (this: ComposerState): void {
    const draft = this.draft;

    if (draft && draft.id() && !draft.exists) {
      // Draft was deleted before autosave, no need to save.
      return;
    }

    this.saving = true;
    m.redraw();

    const afterSave = (): void => {
      this.saving = false;
      this.justSaved = true;
      setTimeout(() => {
        this.justSaved = false;
        m.redraw();
      }, 300);
      m.redraw();
    };

    // Helper to serialize relationships for API and filter read-only fields
    const serializeRelationships = (draftData: any): any => {
      // Undeclared keys are merged over this server-side; a stored key the composer never sent (a disabled
      // extension's) has to be sent back to survive.
      Object.keys(draftData).forEach((key) => composerKeys(this).add(key));
      const kept = Object.fromEntries(Object.entries(draft?.extra() || {}).filter(([key]) => !composerKeys(this).has(key)));
      const serialized = { extra: kept, ...draftData };

      // Remove read-only fields that shouldn't be sent to API
      delete serialized.scheduledValidationError;
      delete serialized.updatedAt;

      if (draftData.relationships) {
        serialized.relationships = {};

        Object.keys(draftData.relationships).forEach((relationshipKey: string) => {
          const relationship = draftData.relationships[relationshipKey];

          if (Array.isArray(relationship)) {
            // Convert array of models to JSON:API format with data wrapper
            serialized.relationships[relationshipKey] = {
              data: relationship
                .filter((relModel: any) => relModel && (typeof relModel.id === 'function' ? relModel.id() : relModel.id))
                .map((relModel: any) => ({
                  type: typeof relModel.data?.type === 'function' ? relModel.data.type() : relModel.data?.type || relModel.type?.() || 'unknown',
                  id: typeof relModel.id === 'function' ? relModel.id() : relModel.id,
                })),
            };
          } else if (relationship && typeof relationship === 'object') {
            // Convert single model to JSON:API format with data wrapper
            serialized.relationships[relationshipKey] = {
              data: {
                type:
                  typeof relationship.data?.type === 'function'
                    ? relationship.data.type()
                    : relationship.data?.type || relationship.type?.() || 'unknown',
                id: typeof relationship.id === 'function' ? relationship.id() : relationship.id,
              },
            };
          }
        });
      }

      return serialized;
    };

    if (draft) {
      const rawData = this.data?.();
      if (!rawData) return;

      const updatePayload = serializeRelationships(rawData);
      const attributesBefore = { ...draft.data.attributes };

      draft
        .save(updatePayload)
        .then((savedDraft: any) => {
          // A declared field the response leaves out, such as a write-only one, keeps the value sent.
          const stored = savedDraft.payload.data.attributes.extra || {};
          dropKeys(draft, updatePayload, (key) => key in stored);
          afterSave();
        })
        .catch((saveError: any) => {
          console.error('Draft save failed:', saveError);
          console.error('Response:', saveError.response);
          dropKeys(draft, updatePayload, (key) => !(key in attributesBefore));
          this.saving = false;
          m.redraw();
        });
    } else {
      const rawData = this.data?.();
      if (!rawData) return;

      const createPayload = serializeRelationships(rawData);

      app.store
        .createRecord('drafts')
        .save(createPayload)
        .then((savedDraft: any) => {
          savedDraft.loadRelationships(true);
          this.draft = savedDraft;
          afterSave();
        })
        .catch((createError: any) => {
          console.error('New draft save failed:', createError);
          console.error('Response:', createError.response);
          this.saving = false;
          m.redraw();
        });
    }
  };

  // Add save draft button to composer
  extend('flarum/forum/components/Composer', 'controlItems', function (items) {
    if (
      !(this.state.bodyMatches('flarum/forum/components/DiscussionComposer') || this.state.bodyMatches('flarum/forum/components/ReplyComposer')) ||
      !app.forum.attribute('canSaveDrafts') ||
      // Just position — isFullScreen() is unconditionally true on phones
      // ("we always consider the composer as full-screen" — ComposerState),
      // so qualifying with it meant the minimized composer kept its save
      // button pinned in the mobile header.
      this.state.position === 'minimized'
    )
      return;

    const classNames = ['Button', 'Button--icon', 'Button--link'];

    if (this.state.saving) {
      classNames.push('saving');
    }

    if (this.state.justSaved) {
      classNames.push('justSaved');
    }

    items.add(
      'save-draft',
      <Button
        icon={this.state.justSaved ? 'fas fa-check' : this.state.saving ? 'fas fa-spinner fa-spin' : 'fas fa-floppy-disk'}
        className={classNames.join(' ')}
        itemClassName="App-backControl"
        title={app.translator.trans('fof-drafts.forum.composer.title')}
        aria-label={app.translator.trans('fof-drafts.forum.composer.title')}
        disabled={this.state.saving || this.state.justSaved || this.loading}
        onclick={() => {
          haptic('success');
          this.state.saveDraft();
        }}
      />,
      20
    );
  });

  // Set up autosave. load() is async and core passes it a lazy loader, so the new
  // body is only in place once the returned promise resolves, not when this runs.
  extend(ComposerState.prototype, 'load', function (this: ComposerState, loaded: Promise<unknown>) {
    if (!app.forum.attribute('canSaveDrafts')) return;

    Promise.resolve(loaded).then(
      (componentClass) => {
        // load() resolves empty when confirmExit() kept the current body (and its timer).
        if (!componentClass) return;

        if (
          // @ts-ignore - User preferences access
          app.session.user?.preferences().draftAutosaveEnable &&
          (this.bodyMatches('flarum/forum/components/DiscussionComposer') || this.bodyMatches('flarum/forum/components/ReplyComposer'))
        ) {
          // Overlapping load() calls can both get here; replace the timer rather than leak one.
          if (this.autosaveInterval) clearInterval(this.autosaveInterval);

          // @ts-ignore - User preferences access
          const delay = 1000 * app.session.user?.preferences().draftAutosaveInterval;
          let changedSince: number | null = null;

          // Check every second, so a save comes the full interval after the first unsaved
          // change rather than on a clock that started when the composer opened.
          this.autosaveInterval = setInterval(() => {
            // Dialogs don't pause timers: don't save what the user may be discarding or deleting.
            if (this.pendingDraftExit || this.isConfirmingExit() || app.modal.isModalOpen()) return;

            if (!this.changed?.()) {
              changedSince = null;
              return;
            }

            changedSince ??= Date.now();

            if (Date.now() - changedSince >= delay && !this.saving && !this.loading) {
              changedSince = null;
              this.saveDraft?.();
            }
          }, 1000);
        }
      },
      // A failed load already rejects for load()'s caller; don't report it twice.
      () => {}
    );
  });

  // Clear draft on composer clear
  extend(ComposerState.prototype, 'clear', function (this: ComposerState) {
    this.draft = null;
    this.draftDataKeys = new Set();
    if (this.autosaveInterval) clearInterval(this.autosaveInterval);
  });

  const isEmptyDraft = (draft: Draft): boolean => draft.exists && !draft.title() && !draft.content();

  // changed() returns false whenever the composer has no content, which a title-only discussion draft can be.
  const emptyBodyDiffers = (composer: ComposerState, draft: Draft): boolean =>
    !composer.fields?.content() && (!!draft.content() || (composer.data?.()?.title || '') !== (draft.title() || ''));

  // Model.save() updates the draft before the request is sent, so a save in flight is still at risk.
  override(ComposerState.prototype, 'hasUnsavedChanges', function (this: ComposerState, original: () => boolean) {
    const draft = this.draft;

    return original() && (!draft?.exists || !!this.saving || !!this.changed?.() || emptyBodyDiffers(this, draft));
  });

  override(ComposerState.prototype, 'needsExitConfirmation', function (this: ComposerState, original: () => boolean) {
    return original() || (this.isVisible() && !!this.draft && isEmptyDraft(this.draft));
  });

  override(ComposerState.prototype, 'exitConfirmationMessage', function (this: ComposerState, original: () => Mithril.Children) {
    return this.draft?.exists ? app.translator.trans('fof-drafts.forum.composer.exit_alert') : original();
  });

  override(ComposerState.prototype, 'confirmExit', function (this: ComposerState, original: () => Promise<boolean>) {
    const draft = this.draft;

    if (!draft?.exists || !this.needsExitConfirmation()) return original();

    // close() and load() can both be waiting on the answer; ask once.
    return (this.pendingDraftExit ??= (async () => {
      if (this.hasUnsavedChanges() && !(await original())) return false;

      if (
        isEmptyDraft(draft) &&
        (await app.confirm({
          message: app.translator.trans('fof-drafts.forum.composer.discard_empty_draft_alert'),
          confirmText: app.translator.trans('core.forum.composer.discard_button'),
          cancelText: app.translator.trans('fof-drafts.forum.composer.keep_empty_draft_button'),
          danger: true,
        }))
      ) {
        draft.delete().then(() => {
          adjustDraftCount(-1);
          m.redraw();
        });
      }

      return true;
    })().finally(() => (this.pendingDraftExit = null)));
  });

  // Initialize composer body with draft data
  function initComposerBody(this: any): void {
    Object.keys(this.attrs).forEach((attrKey: string) => {
      if (!['originalContent', 'title', 'user'].includes(attrKey)) {
        this[attrKey] = this.attrs[attrKey];
      } else if (attrKey === 'title') {
        this.title = Stream(this.attrs.title);
      }
    });

    if (this.data) {
      this.composer.data = this.data.bind(this);
    }

    if (this.attrs.draft) {
      this.composer.draft = this.attrs.draft;
    }
  }

  extend('flarum/forum/components/DiscussionComposer', 'oninit', initComposerBody);
  extend('flarum/forum/components/ReplyComposer', 'oninit', initComposerBody);

  function recordOnCreate(this: any): void {
    recordComposerKeys(this.composer);
  }

  extend('flarum/forum/components/DiscussionComposer', 'oncreate', recordOnCreate);
  extend('flarum/forum/components/ReplyComposer', 'oncreate', recordOnCreate);

  // Delete drafts when submitted
  function deleteDraftsOnSubmit(this: any): void {
    if (this.composer.draft) {
      this.composer.draft.delete().then(() => {
        adjustDraftCount(-1);
        m.redraw();
      });
    }
  }

  extend('flarum/forum/components/DiscussionComposer', 'onsubmit', deleteDraftsOnSubmit);
  extend('flarum/forum/components/ReplyComposer', 'onsubmit', deleteDraftsOnSubmit);

  // Handle byobu extension if present
  if ('fof-byobu' in flarum.extensions) {
    extend('ext:fof/byobu/forum/pages/discussions/PrivateDiscussionComposer', 'onsubmit', deleteDraftsOnSubmit);
  }
}
