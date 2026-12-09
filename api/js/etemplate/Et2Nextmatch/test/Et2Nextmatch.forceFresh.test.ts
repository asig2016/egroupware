import {assert} from "@open-wc/testing";
import * as sinon from "sinon";
import {Et2Nextmatch} from "../Et2Nextmatch";

/**
 * Contract under test:
 * - A hard reload (bare `applyFilters()`) turns Et2NextmatchDataProvider's fresh-known-uids
 *   override on and watches the datagrid's loading events to decide when to turn it back off
 *   again (`_armForceFreshKnownUids()`).
 * - A gap between two pages of the same reload (idle, then loading again) cancels the pending
 *   turn-off instead of delaying it.
 * - The listeners come off the datagrid they were added to, even if the widget has rendered a
 *   new one since.
 * - A widget disconnected while a reload is still settling leaves no listeners and no timer.
 *
 * One arming at a time (a second hard reload takes the first one's listeners off before adding
 * its own, the idle timer removes them with the override) is pinned upstream since ec98509ef1 by
 * Et2Nextmatch.forceFreshKnownUids.test.ts - before that fix, five reloads 1.5s apart left 15
 * listeners on a live list and removed 3. This file covers what that one does not.
 *
 * Setup strategy:
 * - A bare `Et2Nextmatch`, deliberately left unmounted (attaching one starts the real datagrid
 *   rendering and data-fetch machinery, which crashes the page in a test fixture - same reason
 *   acemailstor/js/test/NmFilterContract.test.ts constructs one detached), with a plain element
 *   standing in for the datagrid: the arming only ever calls add/removeEventListener on it, and
 *   reload() to start the fetch.
 * - Count those calls, restricted to the `et2-loading-*` events this mechanism uses.
 * - Wait out the real idle timer where the turn-off is under test - it is 1.5s, and faking
 *   timers crashes the renderer here.
 *
 * Pass criteria:
 * - A loading-start between two pages of one reload keeps the override on past the idle time.
 * - Re-arming after the datagrid was replaced cleans up the old grid, not the new one.
 * - Disconnecting the widget leaves no pending timer and no listeners behind.
 */

const egwStub = {
	lang: (label : string) => label,
	image: () => "",
	tooltipBind: () => {},
	tooltipUnbind: () => {},
	preference: (_key? : string) => null as any,
	set_preference: () => {},
	app_name: () => "addressbook",
	link: (url : string) => url,
	uid: () => "nm-force-fresh-test",
	debug: () => {}
};
window.egw = function() { return egwStub; } as any;
Object.assign(window.egw, egwStub);

const wait = (ms : number) => new Promise(resolve => setTimeout(resolve, ms));

const LOADING_EVENTS = ["et2-loading-done", "et2-loading-error", "et2-loading-start"];

/** add/removeEventListener calls for the events this mechanism uses, by event name */
function loadingListenerCounts(spy : sinon.SinonSpy) : Record<string, number>
{
	return spy.getCalls()
		.map(call => String(call.args[0]))
		.filter(type => LOADING_EVENTS.includes(type))
		.reduce((counts, type) =>
		{
			counts[type] = (counts[type] ?? 0) + 1;
			return counts;
		}, {} as Record<string, number>);
}

describe("Et2Nextmatch hard-reload fresh-known-uids arming", () =>
{
	let el : Et2Nextmatch;
	let datagrid : any;
	let provider : { setForceFreshKnownUids : sinon.SinonSpy };
	let added : sinon.SinonSpy;
	let removed : sinon.SinonSpy;

	/** Something that dispatches and records listeners, which is all the arming asks of a grid */
	function stubDatagrid() : any
	{
		const grid : any = document.createElement('div');
		grid.reload = sinon.stub().resolves();
		return grid;
	}

	/**
	 * `_datagrid` is a getter that queries the shadow root for the currently rendered grid, so
	 * a stand-in is put in front of it the same way - which is also how the "the grid was
	 * replaced" case below swaps one for another.
	 */
	function useDatagrid(grid : any)
	{
		Object.defineProperty(el, '_datagrid', {get: () => grid, configurable: true});
	}

	before(() =>
	{
		// One widget for the whole file: it is never attached, so there is nothing per-test
		// state on it besides the arming under test, and building nextmatches is not cheap
		el = new Et2Nextmatch();
	});

	beforeEach(() =>
	{
		(el as any)._forceFreshKnownUidsCleanup?.();
		(el as any)._forceFreshKnownUidsCleanup = null;
		(el as any)._forceFreshKnownUidsIdleTimer = null;

		datagrid = stubDatagrid();
		useDatagrid(datagrid);

		provider = {setForceFreshKnownUids: sinon.spy()};
		(el as any)._dataProvider = provider;

		added = sinon.spy(datagrid, "addEventListener");
		removed = sinon.spy(datagrid, "removeEventListener");
	});

	afterEach(() =>
	{
		sinon.restore();
	});

	it("keeps the override on while pages of the same reload are still arriving", async function()
	{
		// waits past the real 1.5s idle timer to prove the turn-off was cancelled, not delayed
		this.timeout(10000);

		el.applyFilters();
		provider.setForceFreshKnownUids.resetHistory();

		// gap between two pages of one reload: idle, then loading again before the timer fires
		datagrid.dispatchEvent(new CustomEvent("et2-loading-done"));
		await wait(500);
		datagrid.dispatchEvent(new CustomEvent("et2-loading-start"));
		await wait(2500);

		assert.isTrue(provider.setForceFreshKnownUids.notCalled, "the pending turn-off is cancelled, not just delayed");
		const removes = loadingListenerCounts(removed);
		LOADING_EVENTS.forEach(type => assert.isUndefined(removes[type], `the ${type} listener stays on for the next page`));
	});

	it("cleans up the datagrid it armed on, not the one that replaced it", async() =>
	{
		el.applyFilters();

		// a template switch renders a new datagrid - the old one still carries the listeners
		const replacement = stubDatagrid();
		const replacementAdded = sinon.spy(replacement, "addEventListener");
		useDatagrid(replacement);

		el.applyFilters();

		const removes = loadingListenerCounts(removed);
		LOADING_EVENTS.forEach(type =>
		{
			assert.equal(removes[type], 1, `the ${type} listener must come off the grid it went on`);
			assert.equal(loadingListenerCounts(replacementAdded)[type], 1, `and the new grid gets its own ${type} listener`);
		});
	});

	it("leaves nothing pending when the widget is disconnected mid-reload", () =>
	{
		el.applyFilters();

		// the widget is never attached here (see the setup note), so the browser will not call
		// this for us - it is what a real detach runs
		el.disconnectedCallback();

		const removes = loadingListenerCounts(removed);
		LOADING_EVENTS.forEach(type => assert.equal(removes[type], 1, `disconnecting takes the ${type} listener off`));
		assert.isNull((el as any)._forceFreshKnownUidsIdleTimer, "and leaves no timer running");
	});
});
