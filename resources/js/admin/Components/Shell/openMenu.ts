import { ref } from 'vue'

/** The one top-bar menu that is open, by id — opening another closes it. */
export const openMenu = ref<string | null>(null)
