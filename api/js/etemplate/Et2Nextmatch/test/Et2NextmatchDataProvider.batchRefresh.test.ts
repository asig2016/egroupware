/**
 * Et2NextmatchDataProvider.refresh() of several rows for a list with batchRefresh: one request for them
 *
 * Contract under test:
 * - the rows go to the server in one request, with num_rows (without, the server answers its first page only and
 *   the rows past it would be taken as gone); REFRESH_BATCH_SIZE rows a request at most;
 * - a row the server answered (`order`) is updated, one it left out is reported removed;
 * - a row already being refreshed shares that request, and a single-row refresh of a row of the batch joins it;
 * - a failed request rejects and leaves nothing in flight;
 * - without batchRefresh every row is still a request of its own.
 */
import {assert} from "@open-wc/testing";
import {Et2NextmatchDataProvider} from "../Et2NextmatchDataProvider";

type Call = {refresh : string[], start? : number, num_rows? : number, knownUids? : string[]};

/**
 * A host as the provider sees it, whose dataFetch() answers like egw.dataFetch(): the rows answered go into the
 * cache, the callback gets their uids as `order`
 */
function createHost(options : {batchRefresh? : boolean, answer? : (ids : string[]) => string[], fail? : boolean} = {})
{
	const calls : Call[] = [];
	const cache : Record<string, any> = {};
	const pending : Array<() => void> = [];
	const host = document.createElement("div") as any;
	host.id = "nm";
	host.batchRefresh = options.batchRefresh ?? true;
	host.settings = {};
	host.activeFilters = {col_filter: {}};
	host.sortBy = () => {};
	host.getAttribute = () => "nm";
	host.getInstanceManager = () => ({etemplate_exec_id: "exec-1", app: "actpm"});
	host.getArrayMgr = () => ({data: {}, getEntry: (key : string) => key});
	host.getParent = () => ({getArrayMgr: () => ({data: {}})});
	host.getWidgetById = () => null;
	host.refreshColumnVisibility = () => {};
	host.closest = () => null;
	host.egw = () => ({
		app_name: () => "actpm",
		dataGetUIDdata: (uid : string) => cache[uid] ?? null,
		dataRegisterUID: () => {},
		dataFetch: (_execId, request, _filters, _widgetId, callback, _context, knownUids) =>
		{
			calls.push({refresh: [...request.refresh], start: request.start, num_rows: request.num_rows, knownUids});
			if(options.fail)
			{
				return Promise.reject(new Error("request failed"));
			}
			const answered = (options.answer ?? ((ids) => ids))(request.refresh);
			// answered later, as a request is: lets a test start another refresh meanwhile
			pending.push(() =>
			{
				for(const id of answered)
				{
					cache[`actpm::${id}`] = {timestamp: Date.now(), data: {id, amount: 1}};
				}
				for(const id of request.refresh.filter((id) => !answered.includes(id)))
				{
					delete cache[`actpm::${id}`];
				}
				callback({order: answered.map((id) => `actpm::${id}`), total: answered.length, rows: {}});
			});
			return Promise.resolve();
		}
	});
	const answerAll = async() =>
	{
		while(pending.length)
		{
			pending.shift()();
		}
		await new Promise((resolve) => setTimeout(resolve));
	};
	return {host, calls, cache, answerAll};
}

describe("Et2NextmatchDataProvider: one request for several refreshed rows (batchRefresh)", () =>
{
	it("asks for the rows in one request, with as many rows as asked for", async() =>
	{
		const {host, calls, answerAll} = createHost();
		const provider = new Et2NextmatchDataProvider(host);

		const result = provider.refresh(["1", "2", "3"], "update-in-place");
		await answerAll();
		const {rows, removedRowIds} = await result;

		assert.equal(calls.length, 1, "one request");
		assert.deepEqual(calls[0].refresh, ["1", "2", "3"]);
		assert.equal(calls[0].start, 0);
		assert.equal(calls[0].num_rows, 3, "else the server answers its first page only");
		assert.deepEqual(calls[0].knownUids, ["1", "2", "3"]);
		assert.deepEqual(rows.map((row) => row.id).sort(), ["actpm::1", "actpm::2", "actpm::3"]);
		assert.deepEqual(removedRowIds, []);
	});

	it("reports a row the server left out as removed", async() =>
	{
		const {host, answerAll} = createHost({answer: (ids) => ids.filter((id) => id !== "2")});
		const provider = new Et2NextmatchDataProvider(host);

		const result = provider.refresh(["1", "2", "3"], "update-in-place");
		await answerAll();
		const {rows, removedRowIds} = await result;

		assert.deepEqual(rows.map((row) => row.id).sort(), ["actpm::1", "actpm::3"]);
		assert.deepEqual(removedRowIds, ["actpm::2"]);
	});

	it("splits a long list into requests of REFRESH_BATCH_SIZE rows", async() =>
	{
		const {host, calls, answerAll} = createHost();
		const provider = new Et2NextmatchDataProvider(host);
		const size = Et2NextmatchDataProvider.REFRESH_BATCH_SIZE;
		const ids = Array.from({length: 2 * size + 7}, (_, i) => String(i + 1));

		const result = provider.refresh(ids, "update-in-place");
		await answerAll();
		const {rows} = await result;

		assert.deepEqual(calls.map((call) => call.refresh.length), [size, size, 7]);
		assert.deepEqual(calls.map((call) => call.num_rows), [size, size, 7]);
		assert.equal(rows.length, ids.length);
	});

	it("shares the request of a row already being refreshed, and a later single refresh joins the batch", async() =>
	{
		const {host, calls, answerAll} = createHost();
		const provider = new Et2NextmatchDataProvider(host);

		const single = provider.refresh(["2"], "update");
		const batch = provider.refresh(["1", "2", "3"], "update-in-place");
		const joining = provider.refresh(["3"], "update");
		await answerAll();
		const [singleResult, batchResult, joiningResult] = await Promise.all([single, batch, joining]);

		assert.deepEqual(calls.map((call) => call.refresh), [["2"], ["1", "3"]], "row 2 not asked for twice, row 3 once");
		assert.deepEqual(singleResult.rows.map((row) => row.id), ["actpm::2"]);
		assert.deepEqual(batchResult.rows.map((row) => row.id).sort(), ["actpm::1", "actpm::2", "actpm::3"]);
		assert.deepEqual(joiningResult.rows.map((row) => row.id), ["actpm::3"], "its own row, not the batch's");

		// done: a new refresh asks again
		provider.refresh(["1", "3"], "update-in-place");
		await answerAll();
		assert.equal(calls.length, 3);
	});

	it("rejects when the request fails, and leaves no row in flight", async() =>
	{
		const {host, calls} = createHost({fail: true});
		const provider = new Et2NextmatchDataProvider(host);

		let error = null;
		try
		{
			await provider.refresh(["1", "2"], "update-in-place");
		}
		catch(e)
		{
			error = e;
		}
		assert.isNotNull(error);
		try
		{
			await provider.refresh(["1", "2"], "update-in-place");
		}
		catch(e)
		{
			// fails again, as it should: asked again, not answered from a stuck promise
		}
		assert.equal(calls.length, 2);
	});

	it("without batchRefresh each row is a request of its own", async() =>
	{
		const {host, calls, answerAll} = createHost({batchRefresh: false});
		const provider = new Et2NextmatchDataProvider(host);

		const result = provider.refresh(["1", "2", "3"], "update-in-place");
		await answerAll();
		await result;

		assert.deepEqual(calls.map((call) => call.refresh), [["1"], ["2"], ["3"]]);
	});
});
