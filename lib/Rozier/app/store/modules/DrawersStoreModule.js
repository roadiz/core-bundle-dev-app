import { remove } from 'lodash'
import {
    DRAWERS_ADD_INSTANCE,
    DRAWERS_ADD_ITEM,
    DRAWERS_DISABLE_DROPZONE,
    DRAWERS_EDIT_INSTANCE,
    DRAWERS_ENABLE_DROPZONE,
    DRAWERS_INIT_DATA_REQUEST,
    DRAWERS_INIT_DATA_REQUEST_EMPTY,
    DRAWERS_INIT_DATA_REQUEST_FAILED,
    DRAWERS_INIT_DATA_REQUEST_SUCCESS,
    DRAWERS_REMOVE_INSTANCE,
    DRAWERS_REMOVE_ITEM,
    DRAWERS_UPDATE_LIST,
    EXPLORER_CLOSE,
    KEYBOARD_EVENT_ESCAPE,
} from '../../types/mutationTypes'
import * as DrawerApi from '../../api/DrawerApi'
import EntityAwareFactory from '../../factories/EntityAwareFactory'

/**
 * Drawer items known only by their ID: they keep the current value in the form
 * until their data is loaded, and when the server does not return them.
 *
 * @param {Array} ids Scalar IDs, or {document, hotspot, imageCropAlignment} objects
 * @returns {Array}
 */
export function createPlaceholders(ids) {
    const createPlaceholder = (id) => ({
        id,
        nodeTypeName: id,
        classname: '',
        displayable: `#${id}`,
        isPlaceholder: true,
    })

    return (ids || []).filter(Boolean).map((item) => {
        return item.document
            ? { ...item, document: createPlaceholder(item.document) }
            : createPlaceholder(item)
    })
}

/**
 * Replace placeholders with loaded items, matched by ID. Current items are kept
 * as they are: user may have removed, moved or added some during the request.
 *
 * @param {Array} currentItems
 * @param {Array} loadedItems
 * @returns {Array}
 */
export function fillPlaceholders(currentItems, loadedItems) {
    const loadedById = new Map(
        loadedItems.map((item) => [String(item.id), item]),
    )
    const label = window.RozierConfig?.messages?.drawerUnavailableItem

    return currentItems.map((item) => {
        const target = item.document || item
        if (!target.isPlaceholder) {
            return item
        }

        const filled = loadedById.get(String(target.id)) || {
            ...target,
            displayable: label
                ? `${label} (#${target.id})`
                : target.displayable,
        }
        return item.document ? { ...item, document: filled } : filled
    })
}

/**
 * State
 *
 * list: [{
 *    id: ...,
 *    isActive: false,
 *    items: []
 * }]
 */
const state = {
    list: [],
    trans: null,
    selectedDrawer: null,
}

/**
 * Getters
 */
const getters = {
    drawersGetById: (state) => (id) => {
        return state.list.find((drawer) => drawer.id === id)
    },
    getDrawerFilters: (state) => {
        return state.selectedDrawer ? state.selectedDrawer.filters : null
    },
}

/**
 * Actions
 */
const actions = {
    drawersAddInstance({ commit }, drawer) {
        commit(DRAWERS_ADD_INSTANCE, { drawer })
    },
    drawersRemoveInstance({ commit }, drawerToRemove) {
        commit(DRAWERS_REMOVE_INSTANCE, { drawerToRemove })
    },
    drawersInitData(
        { commit },
        { drawer, entity, ids, filters, maxLength, minLength },
    ) {
        commit(DRAWERS_INIT_DATA_REQUEST, {
            drawer,
            entity,
            ids,
            filters,
            maxLength,
            minLength,
        })

        // If no initial ids provided no need to use the api
        if (!ids || ids.length === 0 || !entity) {
            commit(DRAWERS_INIT_DATA_REQUEST_EMPTY, { drawer })
        } else {
            const fetchIds = ids.map((item) => {
                if (item && item.document) {
                    return item.document
                }
                return item
            })
            // If ids provided, fetch data and fill the Drawer
            DrawerApi.getItemsByIds(entity, fetchIds, filters)
                .then((result) => {
                    if (!Array.isArray(result?.items)) {
                        throw new Error('Drawer items could not be loaded')
                    }
                    commit(DRAWERS_INIT_DATA_REQUEST_SUCCESS, {
                        drawer,
                        result,
                    })
                })
                .catch((error) => {
                    commit(DRAWERS_INIT_DATA_REQUEST_FAILED, { drawer, error })
                })
        }
    },
    drawersAddItem({ commit, state }, { drawer, item, newIndex }) {
        let drawerToChange = state.selectedDrawer

        if (drawer) {
            drawerToChange = drawer
        }

        if (!drawerToChange.acceptMore) {
            return
        }

        commit(DRAWERS_ADD_ITEM, { drawer: drawerToChange, item, newIndex })
    },
    drawersMoveItem() {},
    drawersRemoveItem({ commit }, { drawer, item }) {
        commit(DRAWERS_REMOVE_ITEM, { drawer, item })
    },
    drawersExplorerButtonClick({ commit, dispatch }, drawer) {
        commit(DRAWERS_EDIT_INSTANCE, { drawer })

        if (!state.selectedDrawer.isActive) {
            dispatch('explorerClose')
        } else {
            dispatch('explorerOpen', { entity: drawer.entity })
        }
    },
    drawersDropzoneButtonClick({ dispatch }, drawer) {
        if (drawer.isDropzoneEnable) {
            dispatch('drawersDisableDropzone', { drawer })
        } else {
            dispatch('drawersEnableDropzone', { drawer })
        }
    },
    drawersEnableDropzone({ commit }, { drawer }) {
        commit(DRAWERS_ENABLE_DROPZONE, { drawer })
    },
    drawersDisableDropzone({ commit }, { drawer }) {
        commit(DRAWERS_DISABLE_DROPZONE, { drawer })
    },
}

/**
 * Mutations
 */
const mutations = {
    [DRAWERS_ADD_INSTANCE](state, { drawer }) {
        state.list.push({
            entity: null,
            id: drawer._uid,
            isActive: false,
            items: [],
            errorMessage: null,
            isLoading: false,
            filters: {
                nodeTypes: null,
                nodeTypeField: null,
                providerClass: null,
            },
            isDropzoneEnable: false,
            minLength: 0,
            maxLength: 999999,
            acceptMore: true,
        })
    },
    [DRAWERS_REMOVE_INSTANCE](state, { drawerToRemove }) {
        state.list = remove(state.list, (drawer) => {
            return drawer._uid === drawerToRemove._uid
        })
    },
    [DRAWERS_EDIT_INSTANCE](state, { drawer }) {
        // Disable other drawers
        state.list.forEach((item) => {
            if (item !== drawer) {
                item.isActive = false
            }
        })

        // Set accept more
        drawer.acceptMore = drawer.items.length < drawer.maxLength

        // Toggle current drawer
        drawer.isActive = !drawer.isActive

        // Define the drawer as current selected drawer
        state.selectedDrawer = drawer
    },
    [DRAWERS_ADD_ITEM](state, { drawer, item }) {
        drawer.items.push(item)
        drawer.acceptMore = drawer.items.length < drawer.maxLength
    },
    [DRAWERS_UPDATE_LIST](state, { drawer, newList }) {
        drawer.items = newList
        drawer.acceptMore = drawer.items.length < drawer.maxLength
    },
    [DRAWERS_REMOVE_ITEM](state, { drawer, item }) {
        let indexOf = drawer.items.indexOf(item)
        if (indexOf >= 0) {
            drawer.items.splice(indexOf, 1)
        }

        drawer.acceptMore = drawer.items.length < drawer.maxLength
    },
    [EXPLORER_CLOSE](state) {
        // eslint-disable-next-line @typescript-eslint/no-unused-vars
        state = disableActiveDrawer(state)
    },
    [DRAWERS_INIT_DATA_REQUEST_SUCCESS](state, { drawer, result }) {
        drawer.isLoading = false
        drawer.items = fillPlaceholders(drawer.items, result.items)
        drawer.trans = result.trans
    },
    [DRAWERS_INIT_DATA_REQUEST](
        state,
        { drawer, entity, ids, filters, maxLength, minLength },
    ) {
        drawer.isLoading = true
        drawer.items = createPlaceholders(ids)
        drawer.maxLength = maxLength
        drawer.minLength = minLength
        drawer.acceptMore = drawer.items.length < maxLength
        drawer.entity = entity
        drawer.filters = filters
        drawer.currentListingView = EntityAwareFactory.getListingView(entity)
    },
    [DRAWERS_INIT_DATA_REQUEST_FAILED](state, { drawer, error }) {
        drawer.isLoading = false
        drawer.errorMessage =
            window.RozierConfig?.messages?.drawerLoadingError || error.message
    },
    [DRAWERS_INIT_DATA_REQUEST_EMPTY](state, { drawer }) {
        drawer.isLoading = false
    },
    [KEYBOARD_EVENT_ESCAPE](state) {
        // eslint-disable-next-line @typescript-eslint/no-unused-vars
        state = disableActiveDrawer(state)
    },
    [DRAWERS_ENABLE_DROPZONE](state, { drawer }) {
        // Disable other dropzone
        state.list.forEach((drawer) => {
            drawer.isDropzoneEnable = false
        })

        drawer.isDropzoneEnable = true
    },
    [DRAWERS_DISABLE_DROPZONE](state, { drawer }) {
        drawer.isDropzoneEnable = false
    },
}

function disableActiveDrawer(state) {
    state.list.forEach((drawer) => {
        drawer.isActive = false
        drawer.isDropzoneEnable = false
    })

    state.selectedDrawer = null

    return state
}

export default {
    state,
    getters,
    actions,
    mutations,
}
