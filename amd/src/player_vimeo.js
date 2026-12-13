// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Vimeo Player.js adapter, exposing the same interface as player_youtube/player_html5 so
 * amd/src/player.js can drive any of the three sources uniformly: ready(), play(), pause(),
 * seek(seconds), getCurrentTime(), getDuration(), onTimeUpdate(callback), onEnded(callback),
 * getCaptionTracks(), setCaptionTrack(code), setRate(rate), getRate().
 *
 * Unlike the YouTube adapter, Player.js exposes a native 'timeupdate' event, so no polling
 * is needed here.
 *
 * Native controls are disabled (controls: false): the plugin's own timeline bar is the only
 * scrub/play surface, so a second, redundant progress bar never stacks under Vimeo's own.
 *
 * @module     mod_playervideo/player_vimeo
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** @var {Promise|null} Cached Player.js load promise, shared across every player instance. */
let apiPromise = null;

/**
 * Loads the Vimeo Player.js script once, resolving with its Player class.
 *
 * Player.js is a UMD bundle: on a page that has RequireJS (every Moodle page) it registers itself
 * as an anonymous AMD module and never sets window.Vimeo, so it must be loaded through RequireJS.
 *
 * @returns {Promise<Function>} The Vimeo Player class.
 */
const loadApi = () => {
    if (!apiPromise) {
        apiPromise = new Promise((resolve, reject) => {
            window.require(['https://player.vimeo.com/api/player.js'], resolve, reject);
        });
    }

    return apiPromise;
};

/**
 * Creates a Vimeo Player.js instance targeting the given placeholder element.
 *
 * @param {string} targetId Id of the placeholder element Player.js replaces in place.
 * @param {string} embedUrl Resolved embed URL (https://player.vimeo.com/video/{id}?dnt=1).
 * @returns {Promise<object>} The player interface.
 */
export const createPlayer = async(targetId, embedUrl) => {
    const VimeoPlayer = await loadApi();

    // Do Not Track turns off Vimeo's session and statistics tracking of a student who has to watch the video.
    const vimeoplayer = new VimeoPlayer(targetId, {url: embedUrl, controls: false, dnt: true});
    await vimeoplayer.ready();

    return {
        ready: () => Promise.resolve(),
        play: () => vimeoplayer.play(),
        pause: () => vimeoplayer.pause(),
        seek: (seconds) => vimeoplayer.setCurrentTime(seconds),
        getCurrentTime: () => vimeoplayer.getCurrentTime(),
        getDuration: () => vimeoplayer.getDuration(),
        onTimeUpdate: (callback) => vimeoplayer.on('timeupdate', (data) => callback(data.seconds)),
        onEnded: (callback) => vimeoplayer.on('ended', () => callback()),
        // Native captions are a paid Vimeo feature (Pro/Business, videos uploaded after 05/2022)
        // — getTextTracks() legitimately resolves empty for most videos.
        getCaptionTracks: () => vimeoplayer.getTextTracks().then(
            (tracks) => tracks.map((track) => ({code: track.language, label: track.label || track.language}))
        ).catch(() => []),
        setCaptionTrack: (code) => {
            if (code) {
                vimeoplayer.enableTextTrack(code).catch(() => { /* No matching track — ignore. */ });
            } else {
                vimeoplayer.disableTextTrack().catch(() => { /* Nothing to disable — ignore. */ });
            }
        },
        // Playback rate control is a per-video Vimeo setting (Plus/Pro account), same shape of
        // limitation as native captions above — setPlaybackRate() rejects for a video where it
        // was never enabled, so the selector simply has no visible effect there instead of
        // throwing.
        setRate: (rate) => vimeoplayer.setPlaybackRate(rate).catch(() => { /* Not enabled for this video. */ }),
        getRate: () => vimeoplayer.getPlaybackRate().catch(() => 1),
    };
};
