import app from 'flarum/forum/app';
import SettingsPage from 'flarum/forum/components/SettingsPage';
import { jest } from '@jest/globals';
import mq from 'mithril-query';
import addPreferences from '../../../src/forum/addPreferences';
import { bootForum } from '../../helpers';

beforeAll(() => {
  bootForum();
  addPreferences();
  // In the browser the page's lazy chunk registers it, which attaches the hooks above.
  flarum.reg.add('core', 'forum/components/SettingsPage', SettingsPage);
});

describe('SettingsPage', () => {
  it('leaves a guest to core, which sends them to the home page', () => {
    app.session.user = null;
    const setRoute = jest.spyOn(m.route, 'set').mockImplementation(() => {});
    const handleError = jest.spyOn(app, 'handleErrorOnce').mockImplementation(() => {});

    mq(SettingsPage);

    expect(handleError).not.toHaveBeenCalled();
    expect(setRoute).toHaveBeenCalledWith('/', null, { replace: true });
  });
});
