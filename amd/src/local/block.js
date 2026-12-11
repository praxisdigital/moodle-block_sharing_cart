import {BaseComponent} from 'core/reactive';
import {get_string as getString} from 'core/str';
import {getCurrentCourseEditor} from "core_courseformat/courseeditor";
import BaseFactory from "../app/factory";

export default class Block extends BaseComponent {
    /**
     * @type {CourseElement}
     */
    course;

    /**
     * @type {BlockElement}
     */
    block;

    /**
     * @type {QueueElement}
     */
    queue;

    /**
     * Observes the course content DOM so the sharing-cart icon can be
     * re-added whenever core_courseformat replaces a course module's DOM node.
     * @type {MutationObserver}
     */
    #courseContentObserver;

    /** @type {{width: string, height: string}|null} */
    #originalBlockSize = null;

    /**
     * Constructor hook.
     * @param {Object} descriptor
     */
    create(descriptor) {
        // Optional component name for debugging.
        this.name = 'sharing_cart_block';
        // Default query selectors.
        this.selectors = {
            COPY_SECTION_CONTAINER: '#copy_section_container',
        };

        this.canBackupUserdata = descriptor.canBackupUserdata ?? false;
        this.canAnonymizeUserdata = descriptor.canAnonymizeUserdata ?? false;
        this.canBackup = descriptor.canBackup ?? false;
        this.showSharingCartBasket = descriptor.showSharingCartBasket ?? false;
        this.showCopiesQueuedSegmentWhenEmpty = descriptor.showCopiesQueuedSegmentWhenEmpty ?? true;
    }

    /**
     * Static method to create a component instance form the mustache template.
     *
     * @param {String} target
     * @param {Boolean} canBackupUserdata
     * @param {Boolean} canAnonymizeUserdata
     * @param {Boolean} canBackup
     * @param {Boolean} showSharingCartBasket
     * @param {Boolean} showCopiesQueuedSegmentWhenEmpty
     */
    static init(
        target,
        canBackupUserdata,
        canAnonymizeUserdata,
        canBackup,
        showSharingCartBasket,
        showCopiesQueuedSegmentWhenEmpty
    ) {
        return new this({
            element: document.getElementById(target),
            reactive: getCurrentCourseEditor(),
            canBackupUserdata,
            canAnonymizeUserdata,
            canBackup,
            showSharingCartBasket,
            showCopiesQueuedSegmentWhenEmpty
        });
    }

    /**
     * Initial state ready method.
     */
    stateReady() {
        this.baseFactory = BaseFactory.make();
        const {course, block, queue} = this.baseFactory.block().eventHandler().onLoad(
            this.canBackupUserdata,
            this.canAnonymizeUserdata,
            this.canBackup,
            this.showSharingCartBasket,
            this.showCopiesQueuedSegmentWhenEmpty
        );

        this.course = course;
        this.block = block;
        this.queue = queue;

        const courseContents = document.querySelectorAll('.course-content');
        if (courseContents.length > 0) {
            courseContents.forEach(courseContent => {
                const sectionElements = courseContent.querySelectorAll('[data-for="section"]');
                sectionElements.forEach(sectionElement => {
                    const section = this.reactive.state.section.get(sectionElement.dataset.id);
                    this._refreshSection({element: section});
                });

                const courseModuleElements = courseContent.querySelectorAll('[data-for="cmitem"]');
                courseModuleElements.forEach(courseModuleElement => {
                    const courseModule = this.reactive.state.cm.get(courseModuleElement.dataset.id);
                    this._refreshCourseModule({element: courseModule});
                });
            });
        }

        const showCopySectionInBlockSegment = this.getElement(this.selectors.COPY_SECTION_CONTAINER);
        if (showCopySectionInBlockSegment) {
            this._refreshCopySectionOptions();

            const select = showCopySectionInBlockSegment.querySelector('select');
            const copySectionButton = showCopySectionInBlockSegment.querySelector('button');
            copySectionButton.addEventListener('click', async() => {
                await this.block.addSectionBackupToSharingCart(select.value);
            });
        }

        this._initCourseContentObserver();
    }

    /**
     * Sets up a MutationObserver watching the course content area(s) so the
     * sharing-cart icon can be re-added whenever core_courseformat replaces
     * a course module's DOM node
     */
    _initCourseContentObserver() {
        if (!this.showSharingCartBasket || !this.canBackup) {
            return;
        }

        const courseContents = document.querySelectorAll('.course-content');
        if (courseContents.length === 0) {
            return;
        }

        if (this.#courseContentObserver) {
            this.#courseContentObserver.disconnect();
        }

        this.#courseContentObserver = new MutationObserver((mutations) => {
            const affectedCourseModuleIds = new Set();

            mutations.forEach((mutation) => {
                mutation.addedNodes.forEach((node) => {
                    if (!(node instanceof HTMLElement)) {
                        return;
                    }

                    if (node.matches('[data-for="cmitem"]')) {
                        affectedCourseModuleIds.add(node.dataset.id);
                    }

                    node.querySelectorAll('[data-for="cmitem"]').forEach((cmitem) => {
                        affectedCourseModuleIds.add(cmitem.dataset.id);
                    });
                });
            });

            affectedCourseModuleIds.forEach((courseModuleId) => {
                const courseModule = this.reactive.state.cm.get(courseModuleId);
                if (courseModule) {
                    this._refreshCourseModule({element: courseModule});
                }
            });
        });

        courseContents.forEach((courseContent) => {
            this.#courseContentObserver.observe(courseContent, {
                childList: true,
                subtree: true,
            });
        });
    }

    /**
     * Component watchers.
     *
     * @returns {Array} of watchers
     */
    getWatchers() {
        return [
            {watch: `section:created`, handler: this._refreshSection},
            {watch: `section:updated`, handler: this._refreshSection},
            {watch: `section.dragging:created`, handler: this._onDraggingSection},
            {watch: `section.dragging:updated`, handler: this._onDraggingSection},
            {watch: `cm.dragging:created`, handler: this._onDraggingCourseModule},
            {watch: `cm.dragging:updated`, handler: this._onDraggingCourseModule},
            {watch: `cm:created`, handler: this._refreshCourseModule},
            {watch: `cm:updated`, handler: this._refreshCourseModule},
        ];
    }

    async getBackupToSharingCartButton() {
        if (!this._sharingCartButton) {
            this._sharingCartButton = await this.baseFactory.moodle().template().createElementFromTemplate(
                'block_sharing_cart/block/course/add_to_sharing_cart_button',
                {}
            );
        }

        return this._sharingCartButton.cloneNode(true);
    }

    async _refreshCopySectionOptions() {
        const showCopySectionInBlockSegment = this.getElement(this.selectors.COPY_SECTION_CONTAINER);
        if (!showCopySectionInBlockSegment) {
            return;
        }

        const select = showCopySectionInBlockSegment.querySelector('select');
        const selectedValue = select.value;

        const noCourseModulesInSections = await getString('no_course_modules_in_section', 'block_sharing_cart');

        const div = document.createElement('div');

        const option = document.createElement('option');
        option.disabled = true;
        option.text = await getString('choosedots', 'core');
        div.appendChild(option);

        this.reactive.state.section.forEach((section) => {
            const option = document.createElement('option');

            const sectionIsEmpty = section.cmlist.length === 0;
            if (sectionIsEmpty) {
                option.disabled = true;
                option.title = noCourseModulesInSections;
            }

            option.value = section.id;
            option.text = section.title;
            option.selected = Number.parseInt(section.id) === Number.parseInt(selectedValue);

            div.appendChild(option);
        });

        select.innerHTML = div.innerHTML;
    }

    /**
     * Refresh the section.
     * @param {Object} param
     * @param {Object} param.element
     */
    async _refreshSection({element}) {
        this._refreshCopySectionOptions();

        if (this.showSharingCartBasket && this.canBackup) {
            let backupButton = await this.getBackupToSharingCartButton();

            const sectionTitle = document.querySelector(
                '.course-content [data-for="section_title"] .inplaceeditable[data-itemid="' + element.id + '"]'
            );
            if (sectionTitle) {
                const hasBackupButton = sectionTitle.parentElement.querySelector('.add_to_sharing_cart');
                if (!hasBackupButton) {
                    sectionTitle.after(backupButton);

                    backupButton.addEventListener(
                        'click',
                        (e) => {
                            this.block.addSectionBackupToSharingCart(element.id, e.currentTarget);
                        }
                    );
                }
                backupButton = sectionTitle.parentElement.querySelector('.add_to_sharing_cart');

                const disabled = element.cmlist.length === 0;
                backupButton.disabled = disabled;
                backupButton.title = disabled ?
                    await getString('no_course_modules_in_section_description', 'block_sharing_cart') :
                    backupButton.getAttribute('aria-label');
            }
        }
    }

    /**
     * Refresh the course module.
     * @param {Object} param
     * @param {Object} param.element
     */
    async _refreshCourseModule({element}) {
        if (this.showSharingCartBasket && this.canBackup) {
            const backupButton = await this.getBackupToSharingCartButton();

            const courseModuleActionMenu = document.querySelector(
                '.course-content .cm_action_menu[data-cmid="' + element.id + '"]'
            );
            if (!courseModuleActionMenu) {
                setTimeout(() => this._refreshCourseModule({element}), 100);
                return;
            }

            const hasBackupButton = courseModuleActionMenu.querySelector('.add_to_sharing_cart');
            if (!hasBackupButton) {
                courseModuleActionMenu.append(backupButton);

                backupButton.addEventListener(
                    'click',
                    (e) => this.block.addCourseModuleBackupToSharingCart(element.id, e.currentTarget)
                );
            }
        }
    }

    /**
     * On dragging section
     * @param {Object} param
     * @param {Object} param.element
     */
    async _onDraggingSection({element}) {
        if (element.dragging) {
            this._setDraggingState(true);
            this.block.setDraggedSectionId(element.id);
        } else {
            this._setDraggingState(false);
            this.block.setDraggedSectionId(null);
        }
    }

    /**
     * On dragging course module
     * @param {Object} param
     * @param {Object} param.element
     */
    async _onDraggingCourseModule({element}) {
        if (element.dragging) {
            this._setDraggingState(true);
            this.block.setDraggedCourseModuleId(element.id);
        } else {
            this._setDraggingState(false);
            this.block.setDraggedCourseModuleId(null);
        }
    }

    /**
     * Keep queue refreshes from changing the drop target size during a course drag.
     * @param {boolean} dragging
     */
    _setDraggingState(dragging) {
        const element = this.block.getElement();
        if (dragging) {
            if (this.#originalBlockSize === null) {
                const bounds = element.getBoundingClientRect();
                this.#originalBlockSize = {
                    width: element.style.width,
                    height: element.style.height,
                };
                element.style.width = `${bounds.width}px`;
                element.style.height = `${bounds.height}px`;
            }
            element.classList.add('dragging_item');
            return;
        }

        element.classList.remove('dragging_item');
        if (this.#originalBlockSize !== null) {
            element.style.width = this.#originalBlockSize.width;
            element.style.height = this.#originalBlockSize.height;
            this.#originalBlockSize = null;
        }
    }
}
