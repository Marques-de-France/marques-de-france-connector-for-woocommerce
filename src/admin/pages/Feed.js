import { useEffect, useMemo, useState } from "@wordpress/element";
import { __, _n, _x, sprintf } from "@wordpress/i18n";
import apiFetch from "@wordpress/api-fetch";
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	Spinner,
} from "@wordpress/components";
import { chevronLeft } from "@wordpress/icons";
import LoadingState from "../components/LoadingState";
import StatusText from "../components/StatusText";

const { feedFilterMode: initialMode = "TAG" } = window.mdfcforwcAdmin || {};

const PER_PAGE = 25;
const PER_PAGE_OPTIONS = [25, 50, 100];

// Asked before leaving the manual selection with changes not saved (also used by App.js).
export const leaveUnsavedMessage = () =>
	__(
		"Your changes are not saved. Leave without saving?",
		"marques-de-france-connector-for-woocommerce",
	);

export default function Feed({ onUnsavedChange = () => {} }) {
	const [mode, setMode] = useState(initialMode);
	const [products, setProducts] = useState([]);
	const [inFeedCount, setInFeedCount] = useState(0);
	const [loading, setLoading] = useState(true);
	const [error, setError] = useState(null);
	const [switching, setSwitching] = useState(false);
	const [manageMode, setManageMode] = useState(false);
	const [manageProducts, setManageProducts] = useState([]);
	const [manageSearch, setManageSearch] = useState("");
	const [feedSearch, setFeedSearch] = useState("");
	const [resultsPerPage, setResultsPerPage] = useState(PER_PAGE);
	const [feedPage, setFeedPage] = useState(1);
	const [feedTotal, setFeedTotal] = useState(0);
	const [feedTotalPages, setFeedTotalPages] = useState(1);
	const [managePage, setManagePage] = useState(1);
	const [manageTotalPages, setManageTotalPages] = useState(1);
	const [manageTotal, setManageTotal] = useState(0);
	const [manageLoading, setManageLoading] = useState(false);
	const [sortField, setSortField] = useState("name");
	const [sortDir, setSortDir] = useState("asc");
	const [manageSortField, setManageSortField] = useState("name");
	const [manageSortDir, setManageSortDir] = useState("asc");
	const [isInitialized, setIsInitialized] = useState(false);
	const [feedLoading, setFeedLoading] = useState(false);
	const [feedError, setFeedError] = useState(null);
	const [isModeModalOpen, setIsModeModalOpen] = useState(false);
	const [isGuidanceModalOpen, setIsGuidanceModalOpen] = useState(false);
	const [pendingMode, setPendingMode] = useState(initialMode);
	// Manual selection: ticking a box only changes the page; « Save » sends every change
	// in one request. known = what the server has (for each product read so far),
	// changes = the boxes whose state differs from it.
	const [known, setKnown] = useState(() => new Map());
	const [changes, setChanges] = useState(() => new Map());
	const [appliedSearch, setAppliedSearch] = useState("");
	const [allMatching, setAllMatching] = useState(null);
	const [selectingAll, setSelectingAll] = useState(false);
	const [saving, setSaving] = useState(false);
	const [saveNotice, setSaveNotice] = useState(null);

	const isServerList = mode === "SERVERLIST";

	const fetchProducts = async (
		page = 1,
		search = feedSearch,
		nextMode = mode,
		perPage = resultsPerPage,
	) => {
		try {
			if (!isInitialized) {
				setLoading(true);
			} else {
				setFeedLoading(true);
			}
			setFeedError(null);
			const data = await apiFetch({
				path: `/mdfcforwc/v1/admin/products?page=${page}&per_page=${perPage}${search ? `&search=${encodeURIComponent(search)}` : ""
					}`,
			});
			setProducts(data.products || []);
			setFeedTotal(data.total || 0);
			setInFeedCount(data.inFeedCount ?? data.total ?? 0);
			setMode(nextMode);
			setFeedPage(page);
			setFeedTotalPages(data.total_pages || 1);
		} catch {
			setFeedError(
				__(
					"Failed to load the feed data.",
					"marques-de-france-connector-for-woocommerce",
				),
			);
		} finally {
			setLoading(false);
			setFeedLoading(false);
			setIsInitialized(true);
		}
	};

	const fetchManageProducts = async (
		page = 1,
		search = "",
		perPage = resultsPerPage,
	) => {
		try {
			setManageLoading(true);
			const data = await apiFetch({
				path: `/mdfcforwc/v1/admin/all-products?page=${page}&per_page=${perPage}${search ? `&search=${encodeURIComponent(search)}` : ""
					}`,
			});
			setManageProducts(data.products || []);
			setKnown((current) => {
				const next = new Map(current);
				(data.products || []).forEach((product) =>
					next.set(product.id, Boolean(product.inFeed)),
				);
				return next;
			});
			setAppliedSearch(search);
			setManageTotal(data.total || 0);
			setManageTotalPages(data.total_pages || 1);
			setManagePage(page);
			setInFeedCount(data.inFeedCount ?? inFeedCount);
		} catch {
			setError(
				__(
					"Failed to load the product selection list.",
					"marques-de-france-connector-for-woocommerce",
				),
			);
		} finally {
			setManageLoading(false);
		}
	};

	useEffect(() => {
		fetchProducts();
	}, []);

	const unsavedCount = changes.size;

	// Leaving the page (reload, WordPress menu) with changes not saved: the browser asks.
	// The plugin's own tabs ask through onUnsavedChange (App.js).
	useEffect(() => {
		onUnsavedChange(unsavedCount > 0);

		if (unsavedCount === 0) {
			return undefined;
		}

		const warn = (event) => {
			event.preventDefault();
			event.returnValue = "";
		};
		window.addEventListener("beforeunload", warn);
		return () => window.removeEventListener("beforeunload", warn);
	}, [unsavedCount]);

	const openModeModal = () => {
		setPendingMode(mode);
		setIsModeModalOpen(true);
	};

	const closeModeModal = () => {
		setIsModeModalOpen(false);
		setPendingMode(mode);
	};

	const openGuidanceModal = () => {
		setIsGuidanceModalOpen(true);
	};

	const closeGuidanceModal = () => {
		setIsGuidanceModalOpen(false);
	};

	const handleModeSwitch = async (nextMode) => {
		try {
			setSwitching(true);
			await apiFetch({
				path: "/mdfcforwc/v1/admin/feed-settings",
				method: "PATCH",
				data: { feedFilterMode: nextMode },
			});
			setMode(nextMode);
			await fetchProducts(1, feedSearch, nextMode);
		} catch {
			setError(
				__(
					"Unable to update the feed mode.",
					"marques-de-france-connector-for-woocommerce",
				),
			);
		} finally {
			setSwitching(false);
		}
	};

	const saveModeSelection = async () => {
		await handleModeSwitch(pendingMode);
		setIsModeModalOpen(false);
	};

	const handleResultsPerPageChange = (nextValue, scope = "feed") => {
		const nextPerPage = Number(nextValue);
		setResultsPerPage(nextPerPage);

		if (scope === "manage") {
			setManagePage(1);
			fetchManageProducts(1, appliedSearch, nextPerPage);
			return;
		}

		setFeedPage(1);
		fetchProducts(1, feedSearch, mode, nextPerPage);
	};

	const resetSelection = () => {
		setChanges(new Map());
		setAllMatching(null);
		setSaveNotice(null);
	};

	const openManageMode = () => {
		resetSelection();
		setKnown(new Map());
		setManageMode(true);
		setManagePage(1);
		setManageSearch("");
		fetchManageProducts(1, "");
	};

	const closeManageMode = async () => {
		if (unsavedCount > 0 && !window.confirm(leaveUnsavedMessage())) {
			return;
		}
		resetSelection();
		setManageMode(false);
		await fetchProducts(feedPage, feedSearch);
	};

	const isChecked = (productId) =>
		changes.has(productId)
			? changes.get(productId)
			: Boolean(known.get(productId));

	// entries: [productId, inFeed] pairs. A box set back to what the server has is no
	// longer a change.
	const applyChoices = (entries, savedState = known) => {
		setChanges((current) => {
			const next = new Map(current);
			entries.forEach(([productId, inFeed]) => {
				if (inFeed === Boolean(savedState.get(productId))) {
					next.delete(productId);
				} else {
					next.set(productId, inFeed);
				}
			});
			return next;
		});
		setSaveNotice(null);
	};

	const toggleProduct = (productId) => {
		applyChoices([[productId, !isChecked(productId)]]);
	};

	const pageAllChecked =
		manageProducts.length > 0 &&
		manageProducts.every((product) => isChecked(product.id));

	const toggleSelectAllVisibleProducts = () => {
		applyChoices(manageProducts.map((product) => [product.id, !pageAllChecked]));
	};

	const allMatchingChecked =
		allMatching !== null &&
		allMatching.search === appliedSearch &&
		allMatching.ids.length > 0 &&
		allMatching.ids.every((productId) => isChecked(productId));

	// Every product of the list for the current search, not only this page's.
	const selectAllMatchingProducts = async () => {
		setSelectingAll(true);
		try {
			const data = await apiFetch({
				path: `/mdfcforwc/v1/admin/all-products/ids${appliedSearch ? `?search=${encodeURIComponent(appliedSearch)}` : ""}`,
			});
			const ids = data.ids || [];
			const inFeed = new Set(data.inFeedIds || []);
			const savedState = new Map(known);
			ids.forEach((productId) => savedState.set(productId, inFeed.has(productId)));

			setKnown(savedState);
			applyChoices(
				ids.map((productId) => [productId, true]),
				savedState,
			);
			setAllMatching({ search: appliedSearch, ids });
		} catch {
			setSaveNotice({
				status: "error",
				message: __(
					"Unable to load the products. Please try again.",
					"marques-de-france-connector-for-woocommerce",
				),
			});
		} finally {
			setSelectingAll(false);
		}
	};

	const unselectAllMatchingProducts = () => {
		applyChoices(allMatching.ids.map((productId) => [productId, false]));
	};

	const discardChanges = () => {
		resetSelection();
	};

	const saveSelection = async () => {
		if (unsavedCount === 0 || saving) {
			return;
		}

		const add = [];
		const remove = [];
		changes.forEach((inFeed, productId) =>
			(inFeed ? add : remove).push(productId),
		);

		setSaving(true);
		setSaveNotice(null);
		try {
			const data = await apiFetch({
				path: "/mdfcforwc/v1/admin/feed-selection",
				method: "POST",
				data: { add, remove },
			});
			const count = data.inFeedCount ?? 0;

			setKnown((current) => {
				const next = new Map(current);
				changes.forEach((inFeed, productId) => next.set(productId, inFeed));
				return next;
			});
			setChanges(new Map());
			setInFeedCount(count);
			setSaveNotice({
				status: "success",
				message: sprintf(
					_n(
						"Selection saved: %d product in the feed.",
						"Selection saved: %d products in the feed.",
						count,
						"marques-de-france-connector-for-woocommerce",
					),
					count,
				),
			});
		} catch {
			// The boxes stay as they are, so the merchant can try again.
			setSaveNotice({
				status: "error",
				message: __(
					"The selection could not be saved. Check your connection and try again.",
					"marques-de-france-connector-for-woocommerce",
				),
			});
		} finally {
			setSaving(false);
		}
	};

	const parsePriceValue = (value) => {
		if (typeof value === "number") {
			return Number.isFinite(value) ? value : 0;
		}

		const raw = String(value ?? "")
			.replace(/&nbsp;|&#160;/g, " ")
			.replace(/\s+/g, "");

		const matches = raw.match(/-?\d[\d.,]*/g);
		if (!matches || matches.length === 0) {
			return 0;
		}

		// WooCommerce price_html for discounted products often includes old then final price.
		// We sort by the last displayed numeric value, which corresponds to the final price.
		const candidate = matches[matches.length - 1]
			.replace(/\.(?=\d{3}(\D|$))/g, "")
			.replace(/,(?=\d{3}(\D|$))/g, "")
			.replace(",", ".");

		const numeric = Number(candidate);
		return Number.isFinite(numeric) ? numeric : 0;
	};

	const getSortablePrice = (product) => {
		const preferredValues = [
			product.final_price,
			product.sale_price,
			product.current_price,
			product.price,
		];

		for (const value of preferredValues) {
			if (value === undefined || value === null || value === "") {
				continue;
			}

			return parsePriceValue(value);
		}

		return parsePriceValue(product.price_html);
	};

	const STATUS_LABELS = {
		publish: __("Publish", "marques-de-france-connector-for-woocommerce"),
		draft: __("Draft", "marques-de-france-connector-for-woocommerce"),
		pending: __("Pending", "marques-de-france-connector-for-woocommerce"),
		private: __("Private", "marques-de-france-connector-for-woocommerce"),
		future: __("Scheduled", "marques-de-france-connector-for-woocommerce"),
		trash: __("Trash", "marques-de-france-connector-for-woocommerce"),
		"auto-draft": __(
			"Auto-Draft",
			"marques-de-france-connector-for-woocommerce",
		),
		inherit: __("Inherit", "marques-de-france-connector-for-woocommerce"),
	};

	const formatStatusLabel = (value) => {
		const raw = String(value ?? "").trim().toLowerCase();

		if (STATUS_LABELS[raw]) {
			return STATUS_LABELS[raw];
		}

		if (!raw) {
			return __("Publish", "marques-de-france-connector-for-woocommerce");
		}

		return raw
			.replace(/[_-]+/g, " ")
			.replace(/\b\w/g, (char) => char.toUpperCase());
	};

	// Why the feed leaves a product out (MDFCFORWC_Feed::exclusion_reason() on the server).
	const notSentReasonLabel = (reason) => {
		const labels = {
			not_published: __("Not published", "marques-de-france-connector-for-woocommerce"),
			virtual: __("Virtual product", "marques-de-france-connector-for-woocommerce"),
			out_of_stock: __("Out of stock", "marques-de-france-connector-for-woocommerce"),
			no_price: __("No price", "marques-de-france-connector-for-woocommerce"),
			no_variation: __("No variation available", "marques-de-france-connector-for-woocommerce"),
		};

		return labels[reason] || "";
	};

	const formatAvailabilityLabel = (value) => {
		const raw = String(value ?? "").trim().toLowerCase();

		if (
			raw.includes("in stock") ||
			raw.includes("en stock") ||
			raw.includes("disponible") ||
			raw.includes("available")
		) {
			return __("In stock", "marques-de-france-connector-for-woocommerce");
		}

		if (
			raw.includes("out of stock") ||
			raw.includes("rupture") ||
			raw.includes("indisponible") ||
			raw.includes("unavailable")
		) {
			return __("Out of stock", "marques-de-france-connector-for-woocommerce");
		}

		return value || __("Unknown", "marques-de-france-connector-for-woocommerce");
	};

	const handleSort = (field, scope = "feed") => {
		if (scope === "manage") {
			setManageSortField(field);
			setManageSortDir((current) =>
				current === "asc" && manageSortField === field ? "desc" : "asc",
			);
			return;
		}

		setSortField(field);
		setSortDir((current) =>
			current === "asc" && sortField === field ? "desc" : "asc",
		);
	};

	const sortIndicator = (field, scope = "feed") => {
		const activeField = scope === "manage" ? manageSortField : sortField;
		const activeDir = scope === "manage" ? manageSortDir : sortDir;
		if (field !== activeField) {
			return " ↕";
		}
		return activeDir === "asc" ? " ↑" : " ↓";
	};

	const sortedProducts = useMemo(() => {
		const items = [...products];
		items.sort((a, b) => {
			if (sortField === "price") {
				const diff = getSortablePrice(a) - getSortablePrice(b);
				return sortDir === "asc" ? diff : -diff;
			}
			const left = String(a[sortField] ?? "").toLowerCase();
			const right = String(b[sortField] ?? "").toLowerCase();
			return sortDir === "asc"
				? left.localeCompare(right)
				: right.localeCompare(left);
		});
		return items;
	}, [products, sortField, sortDir]);

	const sortedManageProducts = useMemo(() => {
		const items = [...manageProducts];
		items.sort((a, b) => {
			if (manageSortField === "price") {
				const diff = getSortablePrice(a) - getSortablePrice(b);
				return manageSortDir === "asc" ? diff : -diff;
			}
			const left = String(a[manageSortField] ?? "").toLowerCase();
			const right = String(b[manageSortField] ?? "").toLowerCase();
			return manageSortDir === "asc"
				? left.localeCompare(right)
				: right.localeCompare(left);
		});
		return items;
	}, [manageProducts, manageSortField, manageSortDir]);

	const summaryText = useMemo(() => {
		if (isServerList) {
			return __(
				"Via manual selection from this app",
				"marques-de-france-connector-for-woocommerce",
			);
		}
		return __(
			"Via the product tag field",
			"marques-de-france-connector-for-woocommerce",
		);
	}, [isServerList]);

	const renderPrice = (product) => {
		const value = product.price_html || product.price || "—";

		if (typeof value === "string" && value.includes("<")) {
			return <span dangerouslySetInnerHTML={{ __html: value }} />;
		}

		return value;
	};

	let tableContent;

	if (manageMode) {
		tableContent = (
			<div>
				<form
					className="mdf-filters"
					onSubmit={(event) => {
						event.preventDefault();
						fetchManageProducts(1, manageSearch);
					}}
				>
					<input
						type="search"
						className="mdf-input"
						style={{ flex: 1, minWidth: 180 }}
						placeholder={__(
							"Search products or brands",
							"marques-de-france-connector-for-woocommerce",
						)}
						value={manageSearch}
						onChange={(event) => setManageSearch(event.target.value)}
					/>
					<Button
						type="submit"
						variant="secondary"
						style={{ backgroundColor: "#fff", minHeight: 40, height: 40 }}
						onClick={() => fetchManageProducts(1, manageSearch)}
					>
						{__("Search", "marques-de-france-connector-for-woocommerce")}
					</Button>
				</form>

				<div style={{ marginBottom: 16 }}>
					<Notice status="warning" isDismissible={false}>
						{__(
							"Only select products manufactured in France. These are the products that will appear in the Marques de France guide.",
							"marques-de-france-connector-for-woocommerce",
						)}
					</Notice>
				</div>

				{manageLoading ? (
					<LoadingState
						style={{ padding: "16px 0" }}
					/>
				) : (
					<>
						{manageTotal > 0 && (
							<p className="mdf-sales__summary">
								{sprintf(_n("%d product", "%d products", manageTotal, "marques-de-france-connector-for-woocommerce"), manageTotal)}
							</p>
						)}
						{pageAllChecked && manageTotal > manageProducts.length && (
							<div className="mdf-select-all-line">
								{allMatchingChecked ? (
									<>
										<span>
											{sprintf(
												__("All %d products are selected.", "marques-de-france-connector-for-woocommerce"),
												allMatching.ids.length,
											)}
										</span>
										<Button
											variant="link"
											disabled={saving}
											onClick={unselectAllMatchingProducts}
										>
											{sprintf(
												__("Unselect all %d products", "marques-de-france-connector-for-woocommerce"),
												allMatching.ids.length,
											)}
										</Button>
									</>
								) : (
									<>
										<span>
											{sprintf(
												_n(
													"The %d product on this page is selected.",
													"All %d products on this page are selected.",
													manageProducts.length,
													"marques-de-france-connector-for-woocommerce",
												),
												manageProducts.length,
											)}
										</span>
										<Button
											variant="link"
											disabled={saving || selectingAll}
											onClick={selectAllMatchingProducts}
										>
											{sprintf(
												__("Select all %d products", "marques-de-france-connector-for-woocommerce"),
												manageTotal,
											)}
										</Button>
										{selectingAll && <Spinner />}
									</>
								)}
							</div>
						)}
						<div className="mdf-table-wrap">
							<table className="mdf-table">
								<thead>
									<tr>
										<th style={{ width: 46 }}>
											<input
												type="checkbox"
												aria-label={__("Select all products on this page", "marques-de-france-connector-for-woocommerce")}
												checked={pageAllChecked}
												disabled={saving}
												onChange={toggleSelectAllVisibleProducts}
												aria-label={__("Select all products on this page", "marques-de-france-connector-for-woocommerce")}
											/>
										</th>
										<th>
											<button
												type="button"
												className={`mdf-sort-btn${manageSortField === "name"
													? " mdf-sort-btn--active"
													: ""
													}`}
												onClick={() => handleSort("name", "manage")}
											>
												{__(
													"Product",
													"marques-de-france-connector-for-woocommerce",
												)}
												{sortIndicator("name", "manage")}
											</button>
										</th>
										<th>
											<button
												type="button"
												className={`mdf-sort-btn${manageSortField === "brand"
													? " mdf-sort-btn--active"
													: ""
													}`}
												onClick={() => handleSort("brand", "manage")}
											>
												{__(
													"Brand",
													"marques-de-france-connector-for-woocommerce",
												)}
												{sortIndicator("brand", "manage")}
											</button>
										</th>
										<th>
											<button
												type="button"
												className={`mdf-sort-btn${manageSortField === "price"
													? " mdf-sort-btn--active"
													: ""
													}`}
												onClick={() => handleSort("price", "manage")}
											>
												{__(
													"Price",
													"marques-de-france-connector-for-woocommerce",
												)}
												{sortIndicator("price", "manage")}
											</button>
										</th>
										<th>
											{__(
												"Availability",
												"marques-de-france-connector-for-woocommerce",
											)}
										</th>
										<th>
											{__(
												"Status",
												"marques-de-france-connector-for-woocommerce",
											)}
										</th>
									</tr>
								</thead>
								<tbody>
									{sortedManageProducts.map((product) => {
										const availabilityLabel = formatAvailabilityLabel(
											product.availability,
										);
										const statusLabel = formatStatusLabel(
											product.status || product.feed_status,
										);

										return (
											<tr key={product.id}>
												<td>
													<input
														type="checkbox"
														checked={isChecked(product.id)}
														disabled={saving}
														onChange={() => toggleProduct(product.id)}
													/>
												</td>
												<td>
													<div className="mdf-feed-product-cell">
														<img
															src={product.image}
															alt=""
															className="mdf-feed-thumb"
														/>
														<div>
															<a
																href={`/wp-admin/post.php?post=${product.id}&action=edit`}
																target="_blank"
																rel="noopener noreferrer"
																style={{ color: "#051440", textDecoration: "underline" }}
															>
																{product.name}
															</a>
															{Number(product.total_variants || 0) > 0 && (
																<span
																	style={{
																		marginLeft: 8,
																		display: "inline-flex",
																		alignItems: "center",
																		padding: "2px 8px",
																		borderRadius: 999,
																		background: "#0000000f",
																		color: "#616161",
																		fontSize: 11,
																		fontWeight: 600,
																		lineHeight: 1.2,
																	}}
																>
																	{sprintf(
																		_n("%d variation", "%d variations", product.total_variants, "marques-de-france-connector-for-woocommerce"),
																		product.total_variants,
																	)}
																</span>
															)}
														</div>
													</div>
												</td>
												<td>{product.brand || "—"}</td>
												<td>{renderPrice(product)}</td>
												<td>
													<StatusText tone={"out of stock" === product.availability ? "error" : "success"}>
														{availabilityLabel}
													</StatusText>
												</td>
												<td>
													<StatusText tone={"publish" === (product.status || product.feed_status) ? "success" : "neutral"}>
														{statusLabel}
													</StatusText>
												</td>
											</tr>
										);
									})}
								</tbody>
							</table>
						</div>
						<div
							className="mdf-pagination"
							style={{
								display: "flex",
								justifyContent: "flex-end",
								alignItems: "center",
								gap: 12,
								marginTop: 16,
							}}
						>
							{manageTotalPages > 1 && (
								<div style={{ display: "flex", alignItems: "center", gap: 8 }}>
									<div className="mdf-pagination-content">
										<span className="mdf-pagination__info">
											{__("Page", "marques-de-france-connector-for-woocommerce")} {managePage} / {manageTotalPages}
										</span>

										<Button
											variant="secondary"
											style={{ backgroundColor: "#fff" }}
											disabled={managePage <= 1}
											onClick={() => fetchManageProducts(managePage - 1, appliedSearch)}
										>
											{__("Previous", "marques-de-france-connector-for-woocommerce")}
										</Button>
										<Button
											variant="secondary"
											style={{ backgroundColor: "#fff" }}
											disabled={managePage >= manageTotalPages}
											onClick={() => fetchManageProducts(managePage + 1, appliedSearch)}
										>
											{__("Next", "marques-de-france-connector-for-woocommerce")}
										</Button>
									</div>
									<div className="mdf-pagination-content">
										<label htmlFor="manage-results-per-page" style={{ fontSize: 13, color: "#50575e" }}>
											{__("Results per page", "marques-de-france-connector-for-woocommerce")}
										</label>
										<select
											id="manage-results-per-page"
											className="mdf-select"
											value={resultsPerPage}
											onChange={(event) => handleResultsPerPageChange(event.target.value, "manage")}
										>
											{PER_PAGE_OPTIONS.map((option) => (
												<option key={option} value={option}>{option}</option>
											))}
										</select>
									</div>
								</div>
							)}
						</div>
					</>
				)}

				{(unsavedCount > 0 || saveNotice) && (
					<div className="mdf-selection-bar" aria-live="polite">
						{saveNotice && (
							<Notice
								status={saveNotice.status}
								isDismissible
								onRemove={() => setSaveNotice(null)}
							>
								{saveNotice.message}
							</Notice>
						)}
						{unsavedCount > 0 && (
							<div className="mdf-selection-bar__row">
								<strong>
									{sprintf(
										_n(
											"%d unsaved change",
											"%d unsaved changes",
											unsavedCount,
											"marques-de-france-connector-for-woocommerce",
										),
										unsavedCount,
									)}
								</strong>
								<div className="mdf-selection-bar__actions">
									<Button
										variant="secondary"
										disabled={saving}
										onClick={discardChanges}
									>
										{__("Discard changes", "marques-de-france-connector-for-woocommerce")}
									</Button>
									<Button
										variant="primary"
										isBusy={saving}
										disabled={saving}
										onClick={saveSelection}
									>
										{saving
											? __("Saving…", "marques-de-france-connector-for-woocommerce")
											: __("Save", "marques-de-france-connector-for-woocommerce")}
									</Button>
								</div>
							</div>
						)}
					</div>
				)}
			</div>
		);
	} else {
		tableContent = (
			<>
				<form
					className="mdf-filters"
					onSubmit={(event) => {
						event.preventDefault();
						fetchProducts(1, feedSearch);
					}}
				>
					<input
						type="search"
						className="mdf-input"
						style={{ flex: 1, minWidth: 180 }}
						placeholder={__(
							"Search products or brands",
							"marques-de-france-connector-for-woocommerce",
						)}
						value={feedSearch}
						onChange={(event) => setFeedSearch(event.target.value)}
					/>
					<Button
						type="submit"
						variant="secondary"
						style={{ backgroundColor: "#fff", minHeight: 40, height: 40 }}
						onClick={() => fetchProducts(1, feedSearch)}
					>
						{__("Search", "marques-de-france-connector-for-woocommerce")}
					</Button>
					{isServerList && (
						<Button
							type="button"
							variant="primary"
							style={{ minHeight: 40, height: 40 }}
							onClick={openManageMode}
						>
							{__(
								"Modify selection",
								"marques-de-france-connector-for-woocommerce",
							)}
						</Button>
					)}
				</form>
				{feedTotal > 0 && (
					<p className="mdf-sales__summary">
						{isServerList
							? sprintf(_n("%d product selected", "%d products selected", feedTotal, "marques-de-france-connector-for-woocommerce"), feedTotal)
							: sprintf(_n("%d product", "%d products", feedTotal, "marques-de-france-connector-for-woocommerce"), feedTotal)}
					</p>
				)}
				<div className="mdf-table-wrap">
					<table className="mdf-table">
						<thead>
							<tr>
								<th>
									<button
										type="button"
										className={`mdf-sort-btn${sortField === "name" ? " mdf-sort-btn--active" : ""
											}`}
										onClick={() => handleSort("name")}
									>
										{__(
											"Product",
											"marques-de-france-connector-for-woocommerce",
										)}
										{sortIndicator("name")}
									</button>
								</th>
								<th>
									<button
										type="button"
										className={`mdf-sort-btn${sortField === "brand" ? " mdf-sort-btn--active" : ""
											}`}
										onClick={() => handleSort("brand")}
									>
										{__("Brand", "marques-de-france-connector-for-woocommerce")}
										{sortIndicator("brand")}
									</button>
								</th>
								<th>
									<button
										type="button"
										className={`mdf-sort-btn${sortField === "price" ? " mdf-sort-btn--active" : ""
											}`}
										onClick={() => handleSort("price")}
									>
										{__("Price", "marques-de-france-connector-for-woocommerce")}
										{sortIndicator("price")}
									</button>
								</th>
								<th>
									{__(
										"Availability",
										"marques-de-france-connector-for-woocommerce",
									)}
								</th>
								<th>
									{__("Status", "marques-de-france-connector-for-woocommerce")}
								</th>
								<th>
									{_x("Sending", "feed column", "marques-de-france-connector-for-woocommerce")}
								</th>
							</tr>
						</thead>
						<tbody>
							{feedLoading ? (
								<tr>
									<td
										colSpan={6}
										className="mdf-table__loading"
										style={{ textAlign: "center" }}
									>
										<LoadingState
											style={{ margin: "0 auto" }}
										/>
									</td>
								</tr>
							) : feedError ? (
								<tr>
									<td colSpan={6}>
										<div className="mdf-error">{feedError}</div>
									</td>
								</tr>
							) : sortedProducts.length === 0 ? (
								<tr>
									<td colSpan={6} className="mdf-table__empty">
										{isServerList
											? __(
												"No products are currently selected for the feed.",
												"marques-de-france-connector-for-woocommerce",
											)
											: __(
												"No products are currently returned in the feed view.",
												"marques-de-france-connector-for-woocommerce",
											)}
									</td>
								</tr>
							) : (
								sortedProducts.map((product) => {
									const availabilityLabel = formatAvailabilityLabel(
										product.availability,
									);
									const statusLabel = formatStatusLabel(
										product.status || product.feed_status,
									);

									return (
										<tr key={product.id}>
											<td>
												<div className="mdf-feed-product-cell">
													<img
														src={product.image}
														alt=""
														className="mdf-feed-thumb"
													/>
													<div>
														<a
															href={`/wp-admin/post.php?post=${product.id}&action=edit`}
															target="_blank"
															rel="noopener noreferrer"
															style={{ color: "#051440", textDecoration: "underline" }}
														>
															{product.name}
														</a>
														{Number(product.total_variants || 0) > 0 && (
															<span
																style={{
																	marginLeft: 8,
																	display: "inline-flex",
																	alignItems: "center",
																	padding: "2px 8px",
																	borderRadius: 999,
																	background: "#0000000f",
																	color: "#616161",
																	fontSize: 11,
																	fontWeight: 600,
																	lineHeight: 1.2,
																}}
															>
																{sprintf(
																	_n("%d variation", "%d variations", product.total_variants, "marques-de-france-connector-for-woocommerce"),
																	product.total_variants,
																)}
															</span>
														)}
													</div>
												</div>
											</td>
											<td>{product.brand || "—"}</td>
											<td>{renderPrice(product)}</td>
											<td>
												<StatusText tone={"out of stock" === product.availability ? "error" : "success"}>
													{availabilityLabel}
												</StatusText>
											</td>
											<td>
												<StatusText tone={"publish" === (product.status || product.feed_status) ? "success" : "neutral"}>
													{statusLabel}
												</StatusText>
											</td>
											<td>
												<StatusText tone={product.sent ? "success" : "error"}>
													{product.sent
														? _x("Sent", "product feed", "marques-de-france-connector-for-woocommerce")
														: _x("Not sent", "product feed", "marques-de-france-connector-for-woocommerce")}
												</StatusText>
												{!product.sent && (
													<div className="mdf-feed-reason">
														{notSentReasonLabel(product.not_sent_reason)}
													</div>
												)}
												{product.sent &&
													product.total_variants > 0 &&
													product.sent_variants < product.total_variants && (
														<div className="mdf-feed-reason">
															{sprintf(
																_n(
																	"%1$d of %2$d variation sent",
																	"%1$d of %2$d variations sent",
																	product.sent_variants,
																	"marques-de-france-connector-for-woocommerce",
																),
																product.sent_variants,
																product.total_variants,
															)}
														</div>
													)}
											</td>
										</tr>
									);
								})
							)}
						</tbody>
					</table>
				</div>
				{products.length > 0 && (
					<div className="mdf-pagination">
						<div className="mdf-pagination-content">
							<span className="mdf-pagination__info">
								{__("Page", "marques-de-france-connector-for-woocommerce")}{" "}
								{feedPage} / {feedTotalPages}
							</span>

							<Button
								variant="secondary"
								style={{ backgroundColor: "#fff" }}
								disabled={feedPage <= 1}
								onClick={() => fetchProducts(feedPage - 1, feedSearch)}
							>
								{__("Previous", "marques-de-france-connector-for-woocommerce")}
							</Button>
							<Button
								variant="secondary"
								style={{ backgroundColor: "#fff" }}
								disabled={feedPage >= feedTotalPages}
								onClick={() => fetchProducts(feedPage + 1, feedSearch)}
							>
								{__("Next", "marques-de-france-connector-for-woocommerce")}
							</Button>
						</div>
						<div className="mdf-pagination-content">
							<label htmlFor="feed-results-per-page" style={{ fontSize: 13, color: "#50575e" }}>
								{__("Results per page", "marques-de-france-connector-for-woocommerce")}
							</label>
							<select
								id="feed-results-per-page"
								className="mdf-select"
								value={resultsPerPage}
								onChange={(event) => handleResultsPerPageChange(event.target.value, "feed")}
							>
								{PER_PAGE_OPTIONS.map((option) => (
									<option key={option} value={option}>{option}</option>
								))}
							</select>
						</div>
					</div>
				)}
			</>
		);
	}

	if (loading) {
		return (
			<div className="mdf-page">
				<LoadingState
					style={{ padding: "24px 0" }}
				/>
			</div>
		);
	}

	return (
		<div className="mdf-page mdf-feed-page">
			{error && <div className="mdf-error">{error}</div>}

			{!manageMode && (
				<div className="mdf-card mdf-feed-card">
					<div className="mdf-chart-controls">
						<strong style={{ fontSize: 14, color: "#051440" }}>
							{__("Selection method", "marques-de-france-connector-for-woocommerce")}
						</strong>
					</div>
					<p className="mdf-feed-copy">{summaryText}</p>
					<div className="mdf-feed-actions">
						<Button
							variant="primary"
							onClick={openModeModal}
							disabled={switching}
						>
							{__("Change", "marques-de-france-connector-for-woocommerce")}
						</Button>
					</div>
				</div>
			)}

			{!manageMode && !isServerList && (
				<div className="mdf-card mdf-feed-card" style={{ marginBottom: 16 }}>
					<div className="mdf-chart-controls">
						<strong style={{ fontSize: 14, color: "#051440" }}>
							{__(
								"How to include products in the feed?",
								"marques-de-france-connector-for-woocommerce",
							)}
						</strong>
					</div>
					<p className="mdf-feed-copy">
						{__(
							"Add the tag ",
							"marques-de-france-connector-for-woocommerce",
						)}
						<code
							style={{
								background: "#f0f0f0",
								border: "1px solid #dddddd",
								borderRadius: 3,
								padding: "1px 5px",
								fontSize: 12,
							}}
						>
							{__("marques-de-france", "marques-de-france-connector-for-woocommerce")}
						</code>
						{__(
							" to the products you want to list on Marques de France. Selected products must be manufactured in France.",
							"marques-de-france-connector-for-woocommerce",
						)}
					</p>
					<div className="mdf-feed-actions" style={{ display: "flex", gap: 12, flexWrap: "wrap" }}>
						<Button
							variant="primary"
							onClick={() => {
								window.open(
									"/wp-admin/edit.php?post_type=product",
									"_blank",
									"noopener,noreferrer",
								);
							}}
							disabled={switching}
						>
							{__("Edit products in bulk", "marques-de-france-connector-for-woocommerce")}
						</Button>
						<Button
							variant="link"
							style={{ backgroundColor: "#fff" }}
							onClick={openGuidanceModal}
							disabled={switching}
						>
							{__("How to do ?", "marques-de-france-connector-for-woocommerce")}
						</Button>
					</div>
				</div>
			)}

			{!manageMode && (
				<div style={{ marginBottom: 16 }}>
					<Notice status="info" isDismissible={false}>
						{__(
							"Unpublished, virtual, out-of-stock products and products without a price are not sent: the Sending column gives the reason for each product.",
							"marques-de-france-connector-for-woocommerce",
						)}
					</Notice>
				</div>
			)}

			{isGuidanceModalOpen && (
				<Modal
					title={__("How to add the marques-de-france tag?", "marques-de-france-connector-for-woocommerce")}
					onRequestClose={closeGuidanceModal}
				>
					<div style={{ display: "grid", gap: 12 }}>
						<div style={{ display: "grid", gap: 12 }}>
							{[
								{
									number: "1",
									title: __(
										"Go to Products",
										"marques-de-france-connector-for-woocommerce",
									),
									text: __(
										"From your WordPress admin, go to Products.",
										"marques-de-france-connector-for-woocommerce",
									),
								},
								{
									number: "2",
									title: __(
										"Select a product",
										"marques-de-france-connector-for-woocommerce",
									),
									text: __(
										"Open a product made in France.",
										"marques-de-france-connector-for-woocommerce",
									),
								},
								{
									number: "3",
									title: __(
										"Add the tag ",
										"marques-de-france-connector-for-woocommerce",
									),
									text: (
										<>
											{__(
												"In the product page, add the tag ",
												"marques-de-france-connector-for-woocommerce",
											)}{" "}
											<code
												style={{
													background: "#f0f0f0",
													border: "1px solid #dddddd",
													borderRadius: 3,
													padding: "1px 5px",
													fontSize: 12,
												}}
											>
												marques-de-france
											</code>
											{" "}
											{__(
												"in the Tags field.",
												"marques-de-france-connector-for-woocommerce",
											)}
										</>
									),
								},
								{
									number: "4",
									title: __(
										"Save",
										"marques-de-france-connector-for-woocommerce",
									),
									text: __(
										"Click Update. The product will appear in the feed.",
										"marques-de-france-connector-for-woocommerce",
									),
								},
							].map((step, index, array) => (
								<div key={step.number} style={{ display: "flex", gap: 12 }}>
									<div
										style={{
											display: "flex",
											flexDirection: "column",
											alignItems: "center",
											width: 28,
											flexShrink: 0,
										}}
									>
										<div
											style={{
												width: 28,
												height: 28,
												borderRadius: "50%",
												background: "#051440",
												color: "#fff",
												display: "flex",
												alignItems: "center",
												justifyContent: "center",
												fontWeight: 600,
												fontSize: 13,
											}}
										>
											{step.number}
										</div>
										{index < array.length - 1 && (
											<div
												style={{
													width: 2,
													background: "#e1e1e1",
													flex: 1,
													minHeight: 0,
													marginTop: 0,
													marginBottom: 0,
												}}
											/>
										)}
									</div>
									<div style={{ paddingBottom: 20, flex: 1 }}>
										<p style={{ fontWeight: 600, margin: "0 0 4px", color: "#1d2327" }}>{step.title}</p>
										<p style={{ margin: 0, color: "#757575", lineHeight: 1.5 }}>{step.text}</p>
									</div>
								</div>
							))}
						</div>

						<hr style={{ border: "1px solid #e1e1e1", margin: "16px 0" }} />

						<div style={{ display: "grid", gap: 6 }}>
							<p style={{ fontWeight: 600, margin: "0 0 4px", color: "#1d2327" }}>
								{__("How to bulk edit?", "marques-de-france-connector-for-woocommerce")}
							</p>
							<p style={{ margin: 0, color: "#757575", lineHeight: 1.5 }}>
								{__(
									"To add the tag to multiple products at once, select them in the product list, then choose Edit from the Bulk actions dropdown and add the tag in the Tags field.",
									"marques-de-france-connector-for-woocommerce",
								)}
							</p>
						</div>

					</div>
				</Modal>
			)}

			{isModeModalOpen && (
				<Modal
					title={__("Change mode", "marques-de-france-connector-for-woocommerce")}
					onRequestClose={closeModeModal}
				>
					<div style={{ display: "grid", gap: 16, minWidth: 420 }}>
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={__(
								"Selection method",
								"marques-de-france-connector-for-woocommerce",
							)}
							value={pendingMode}
							options={[
								{
									label: __(
										"Via manual selection from this app",
										"marques-de-france-connector-for-woocommerce",
									),
									value: "SERVERLIST",
								},
								{
									label: __(
										"Via the product tag field (Recommended)",
										"marques-de-france-connector-for-woocommerce",
									),
									value: "TAG",
								},
							]}
							onChange={(value) => setPendingMode(value)}
						/>
						<div
							role="separator"
							aria-hidden="true"
							style={{ borderTop: "1px solid #e1e1e1", margin: "8px 0" }}
						/>
						<div style={{ display: "grid", gap: 32 }}>
							<div>
								<strong style={{ fontSize: 13 }}>
									{__(
										"Via the product tag field (recommended)",
										"marques-de-france-connector-for-woocommerce",
									)}
								</strong>
								<p style={{ margin: 0, color: "#50575e", lineHeight: 1.5 }}>
									{__(
										"Simply add the tag ",
										"marques-de-france-connector-for-woocommerce",
									)}
									<code
										style={{
											background: "#f0f0f0",
											border: "1px solid #dddddd",
											borderRadius: 3,
											padding: "1px 5px",
											fontSize: 12,
										}}
									>
										{__("marques-de-france", "marques-de-france-connector-for-woocommerce")}
									</code>
									{__(
										" to each of your products manufactured in France. This is the simplest and most direct method.",
										"marques-de-france-connector-for-woocommerce",
									)}
								</p>
							</div>
							<div>
								<strong style={{ fontSize: 13 }}>
									{__(
										"Via manual selection from this app",
										"marques-de-france-connector-for-woocommerce",
									)}
								</strong>
								<p style={{ margin: 0, color: "#50575e", lineHeight: 1.5 }}>
									{__(
										"Manually select products directly from this app. Choose this option if your product tag field is used to display information in your theme.",
										"marques-de-france-connector-for-woocommerce",
									)}
								</p>
							</div>
						</div>
						<div style={{ display: "flex", justifyContent: "flex-end", gap: 8 }}>
							<Button
								variant="secondary"
								style={{ backgroundColor: "#fff" }}
								onClick={closeModeModal}
							>
								{__("Cancel", "marques-de-france-connector-for-woocommerce")}
							</Button>
							<Button
								variant="primary"
								onClick={saveModeSelection}
								disabled={switching || pendingMode === mode}
							>
								{switching ? (
									<span
										style={{
											display: "inline-flex",
											alignItems: "center",
											gap: 8,
										}}
									>
										<Spinner
											style={{ width: 16, height: 16 }}
											aria-label={__(
												"Saving feed mode…",
												"marques-de-france-connector-for-woocommerce",
											)}
										/>
										{__("Saving…", "marques-de-france-connector-for-woocommerce")}
									</span>
								) : (
									__("Save", "marques-de-france-connector-for-woocommerce")
								)}
							</Button>
						</div>
					</div>
				</Modal>
			)}

			{manageMode && (
				<div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", marginBottom: 16, gap: 12 }}>
					<Button
						type="button"
						variant="tertiary"
						icon={chevronLeft}
						iconPosition="left"
						style={{ minHeight: 40, height: 40 }}
						onClick={closeManageMode}
					>
						{__("Back to feed", "marques-de-france-connector-for-woocommerce")}
					</Button>
					<Button
						type="button"
						variant="primary"
						style={{ minHeight: 40, height: 40 }}
						isBusy={saving}
						disabled={unsavedCount === 0 || saving}
						onClick={saveSelection}
					>
						{__("Save", "marques-de-france-connector-for-woocommerce")}
					</Button>
				</div>
			)}

			<div className="mdf-chart-card">{tableContent}</div>
		</div>
	);
}
