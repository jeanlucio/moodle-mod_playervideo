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
 * Asks the user to accept the site's AI usage policy before anything is sent to an AI provider.
 *
 * What the user types goes to an external provider, through the AI Hub or the AI subsystem of the core, so, as the
 * AI placements of the core do, the policy dialogue of the core is shown the first time and the answer is kept by
 * the core. The core modules are loaded only when the dialogue is needed.
 *
 * @module     mod_playervideo/ai_policy
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Config from 'core/config';
import ModalEvents from 'core/modal_events';

/** @var {number} How many times the server is asked whether it has recorded the answer. */
const SERVER_CHECKS = 10;

/** @var {number} Milliseconds between two of those checks. */
const SERVER_CHECK_DELAY = 300;

let agreed = true;

/**
 * Waits for a while.
 *
 * @param {number} milliseconds How long to wait; 0 waits until the event being handled is over.
 * @returns {Promise<void>}
 */
const wait = (milliseconds = 0) => new Promise(resolve => setTimeout(resolve, milliseconds));

/**
 * Waits until the server has recorded the acceptance.
 *
 * The accept button of the core records the answer with a request it does not wait for. The server refuses an AI
 * request from a user who has not accepted the policy, so the request that follows the dialogue must not overtake
 * the one that records the answer.
 *
 * @returns {Promise<boolean>} True once the server has the answer, false if it never arrives.
 */
const serverRecorded = async() => {
    const {getPolicyStatus} = await import('core_ai/repository');
    for (let check = 0; check < SERVER_CHECKS; check++) {
        try {
            const {status} = await getPolicyStatus(Config.userId);
            if (status) {
                return true;
            }
        } catch (error) {
            return false;
        }
        await wait(SERVER_CHECK_DELAY);
    }
    return false;
};

/**
 * Receives from the page whether the user has already accepted the policy.
 *
 * @param {boolean} accepted True when the policy was accepted, or when the site has nothing to accept.
 */
export const init = (accepted) => {
    agreed = accepted;
};

/**
 * Makes sure the policy is accepted, showing the dialogue of the core when it is not.
 *
 * @returns {Promise<boolean>} True when the policy is accepted, false when the user closed the dialogue without it.
 */
export const ensure = async() => {
    if (agreed) {
        return true;
    }

    // A core module with a default export only resolves to that export itself.
    const [Policy, PolicyModal] = await Promise.all([
        import('core_ai/policy'),
        import('core_ai/policymodal'),
    ]);

    Policy.preconfigurePolicyState(Config.userId, agreed);
    if (await Policy.getPolicyStatus(Config.userId)) {
        agreed = true;
        return true;
    }

    const modal = await PolicyModal.create();
    // Whichever way the dialogue closes, the answer is read back from the policy module. The accept button of the
    // core closes the dialogue before it records the answer, both in the same click: the answer is read once that
    // click is over.
    const accepted = await new Promise((resolve) => {
        modal.getRoot().on(ModalEvents.hidden, async() => {
            await wait();
            resolve(Boolean(await Policy.getPolicyStatus(Config.userId)));
        });
    });
    agreed = accepted && await serverRecorded();
    return agreed;
};
