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
 * Hide page footer on the reports list page so the table's natural
 * horizontal scrollbar (window scrollbar, since the table is positioned
 * absolute) stays reachable at the bottom of the viewport.
 *
 * @module     tool_tutor_follow/hide_footer
 * @copyright  2026 Jhon Rangel <jrangelardila@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    return {
        init: function() {
            var run = function() {
                var footer = document.getElementById('page-footer');
                if (footer) {
                    footer.style.display = 'none';
                }

                var form = document.getElementById('tool-tutor-follow-send-selected-form');
                if (form) {
                    var pagings = form.querySelectorAll('.paging, nav.pagination');
                    if (pagings.length > 1) {
                        pagings[pagings.length - 1].style.display = 'none';
                    }
                }
            };
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', run);
            } else {
                run();
            }
        }
    };
});
