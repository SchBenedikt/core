/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { ref, shallowRef, type Ref, type ShallowRef } from 'vue';
import type { UiFailure } from '../api-error.js';
import { CoreApi } from '../core-api.js';
import { toUiFailure } from '../failures.js';
import type { HostBridge } from '../host-bridge.js';
import { useHostBridge } from '../plugin.js';
import type {
	UiCapabilitiesReport,
	UiCapabilityManifest,
	UiCapabilityViewer,
} from '../types.js';

export interface CapabilitiesState {
	/** The manifest, or null while loading, after a failure, or on an old core. */
	readonly manifest: Ref<UiCapabilityManifest | null>;
	readonly viewer: Ref<UiCapabilityViewer | null>;
	readonly loading: Ref<boolean>;
	readonly error: ShallowRef<UiFailure | null>;
	/**
	 * Whether a feature may be offered. An unknown manifest (loading, failed
	 * fetch, core without the endpoint) stays permissive so a component never
	 * hides a working action; a loaded manifest is authoritative.
	 */
	isEnabled(feature: string): boolean;
	/** The manifest's reason code for a disabled feature, else null. */
	reason(feature: string): string | null;
	/** Re-fetch the manifest; the explicit invalidation after config changes. */
	reload(): Promise<void>;
}

// One report per bridge: the manifest changes with instance configuration,
// not per component, and a failed fetch is evicted so the next consumer
// retries instead of caching the error.
const reports = new WeakMap<HostBridge, Promise<UiCapabilitiesReport>>();

function loadReport(bridge: HostBridge, force = false): Promise<UiCapabilitiesReport> {
	let report = reports.get(bridge);
	if (report === undefined || force) {
		report = new CoreApi(bridge).capabilities();
		reports.set(bridge, report);
		report.catch(() => {
			if (reports.get(bridge) === report) {
				reports.delete(bridge);
			}
		});
	}

	return report;
}

/**
 * Loads the core capability manifest once per bridge and shares it between
 * components. `reload()` re-fetches after the host signals a configuration
 * or role change; until then the cached report is reused.
 */
export function useCapabilities(): CapabilitiesState {
	const bridge = useHostBridge();
	const manifest = ref<UiCapabilityManifest | null>(null);
	const viewer = ref<UiCapabilityViewer | null>(null);
	const loading = ref(false);
	const error = shallowRef<UiFailure | null>(null);
	let started = false;

	async function fetch(force: boolean): Promise<void> {
		loading.value = true;
		error.value = null;
		try {
			const report = await loadReport(bridge, force);
			manifest.value = report.capabilities;
			viewer.value = report.viewer;
		} catch (failure) {
			// A core without the endpoint or a transport failure leaves the
			// manifest unknown; components then behave as they did before.
			error.value = toUiFailure(failure);
		} finally {
			loading.value = false;
		}
	}

	function ensureLoaded(): void {
		if (!started) {
			started = true;
			void fetch(false);
		}
	}

	ensureLoaded();

	const isEnabled = (feature: string): boolean => {
		const current = manifest.value;
		if (current === null) {
			return true;
		}

		return current.features[feature]?.enabled === true;
	};

	const reason = (feature: string): string | null => {
		const current = manifest.value;
		if (current === null) {
			return null;
		}

		const capability = current.features[feature];
		return capability === undefined ? 'not_configured' : capability.reason;
	};

	return {
		manifest,
		viewer,
		loading,
		error,
		isEnabled,
		reason,
		reload: (): Promise<void> => fetch(true),
	};
}
