import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

/**
 * The pages read «Recursos Humanos»' own OCS API v1 (ApiController). @nextcloud/axios sends the
 * session's request token, and the payload sits inside the OCS envelope.
 *
 * @param path
 * @param params
 */
export async function ocsGet(path, params = {}) {
	const { data } = await axios.get(generateOcsUrl(`/apps/recursos_humanos/api/v1/${path}`), { params })
	return data.ocs.data
}

/**
 *
 * @param path
 * @param body
 */
export async function ocsPost(path, body = {}) {
	const { data } = await axios.post(generateOcsUrl(`/apps/recursos_humanos/api/v1/${path}`), body)
	return data.ocs.data
}

/**
 * Saves a file the API answers, such as a template or a Receipt, as `name`, as the browser saves a download.
 *
 * @param path
 * @param name
 */
export async function ocsDownload(path, name) {
	const { data } = await axios.get(generateOcsUrl(`/apps/recursos_humanos/api/v1/${path}`), { responseType: 'blob' })
	const link = window.document.createElement('a')
	link.href = window.URL.createObjectURL(data)
	link.download = name
	link.click()
	window.URL.revokeObjectURL(link.href)
}

/**
 * The Spanish reason a refused call answers with (aps-common's `{message}`), or null.
 *
 * @param error
 */
export function refusal(error) {
	return error?.response?.data?.ocs?.data?.message ?? null
}
