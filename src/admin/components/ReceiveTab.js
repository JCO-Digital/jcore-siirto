import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Notice,
	Spinner,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import {
	Fragment,
	memo,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import Notices from './Notices';
import LogTable from './LogTable';
import {
	errorText,
	formatBytes,
	formatDate,
	formatDuration,
	rootLabels,
	rowsText,
} from '../utils';

const PATH = '/jcore-siirto/v1/receive';

/**
 * File groups that start unticked: most sites don't need them, and the
 * Composer packages are code that replaces this site's own.
 */
const OPT_IN_ROOTS = [ 'root', 'vendor' ];

/**
 * Entries of a file group listed at a time. A flat uploads folder can have
 * hundreds of thousands, one per file.
 */
const PAGE = 100;

/**
 * Steps in a row that may end in a PHP fatal error before the loop stops. The
 * server records each such error on the job and lowers the load, and stops the
 * job itself after a few; this only guards against a crash it couldn't record.
 */
const MAX_CRASHES = 8;

const EMPTY = [];
const EMPTY_SET = new Set();

/**
 * Statuses in which the browser keeps calling the server to make progress.
 */
const LOOPING = {
	scanning: 'step',
	running: 'step',
	cleaning: 'cleanup',
};

export default function ReceiveTab() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ paused, setPaused ] = useState( false );
	const [ loggedOut, setLoggedOut ] = useState( false );
	const [ offline, setOffline ] = useState( 0 );
	const mounted = useRef( true );
	const crashes = useRef( 0 );

	const call = ( action, body = {} ) => {
		setBusy( true );
		setError( null );
		return apiFetch( {
			path: `${ PATH }/${ action }`,
			method: 'POST',
			data: body,
		} )
			.then( ( result ) => {
				if ( mounted.current ) {
					setData( result );
				}
				return result;
			} )
			.catch( ( e ) => {
				if ( mounted.current ) {
					setError( errorText( e ) );
				}
				throw e;
			} )
			.finally( () => mounted.current && setBusy( false ) );
	};

	useEffect( () => {
		mounted.current = true;
		apiFetch( { path: PATH } )
			.then( setData )
			.catch( ( e ) => setError( errorText( e ) ) );
		return () => {
			mounted.current = false;
		};
	}, [] );

	const status = data?.job?.status;
	const loopAction = LOOPING[ status ];

	// Keep the migration moving while this screen is open. Each call does a
	// few seconds of work on the server and returns the new state.
	useEffect( () => {
		if ( ! loopAction || paused || error ) {
			return;
		}
		// A request that never reached the server, as when the computer
		// sleeps or the network drops, is retried with growing waits instead
		// of stopping the migration. The server keeps the progress.
		const delay = offline
			? Math.min( 60000, 2000 * 2 ** ( offline - 1 ) )
			: 50;
		const timer = setTimeout( () => {
			apiFetch( { path: `${ PATH }/${ loopAction }`, method: 'POST' } )
				.then( ( result ) => {
					if ( mounted.current ) {
						crashes.current = 0;
						setOffline( 0 );
						setData( result );
					}
				} )
				.catch( ( e ) => {
					if ( ! mounted.current ) {
						return;
					}
					if ( e?.code === 'fetch_error' ) {
						setOffline( ( n ) => n + 1 );
					} else if (
						e?.code === 'internal_server_error' &&
						crashes.current < MAX_CRASHES
					) {
						// The step hit a PHP fatal error, such as running out of
						// memory. The server noted it on the job and lowered the
						// load; read where things stand and carry on.
						crashes.current++;
						apiFetch( { path: PATH } )
							.then(
								( result ) =>
									mounted.current && setData( result )
							)
							.catch(
								( e2 ) =>
									mounted.current &&
									setError( errorText( e2 ) )
							);
					} else {
						setError( errorText( e ) );
					}
				} );
		}, delay );
		return () => clearTimeout( timer );
	}, [ data, loopAction, paused, error, offline ] );

	if ( loggedOut ) {
		return <Finished data={ data } />;
	}

	if ( ! data ) {
		return error ? (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		) : (
			<Spinner />
		);
	}

	const job = data.job;
	const common = { data, job, call, busy };

	let body;
	if ( ! job ) {
		body = <ConnectCard { ...common } />;
	} else if ( status === 'scanning' ) {
		body = <ScanningCard { ...common } />;
	} else if ( status === 'connected' ) {
		body = <OptionsCard { ...common } />;
	} else if ( status === 'running' || status === 'cleaning' ) {
		body = (
			<ProgressCard
				{ ...common }
				offline={ offline > 0 }
				paused={ paused }
				setPaused={ setPaused }
			/>
		);
	} else if ( status === 'failed' && ! job.finalize_started ) {
		body = <FailedCard { ...common } />;
	} else if (
		status === 'ready' ||
		status === 'failed' ||
		status === 'finalizing'
	) {
		body = (
			<ConfirmCard
				{ ...common }
				onDone={ ( result ) => {
					if (
						result?.job?.status === 'done' &&
						result.job.options?.database
					) {
						setLoggedOut( true );
					}
				} }
			/>
		);
	} else {
		body = <AfterCard { ...common } />;
	}

	return (
		<>
			<Notices notices={ data.checks.notices } />
			{ error && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }
				</Notice>
			) }
			{ body }
			<Card>
				<CardHeader>
					<h2>{ __( 'Activity', 'jcore-siirto' ) }</h2>
				</CardHeader>
				<CardBody>
					<LogTable entries={ data.log } />
				</CardBody>
			</Card>
		</>
	);
}

function ConnectCard( { data, call, busy } ) {
	const [ key, setKey ] = useState( '' );
	const last = data.last;

	return (
		<Card>
			<CardHeader>
				<h2>{ __( 'Connect to the source site', 'jcore-siirto' ) }</h2>
			</CardHeader>
			<CardBody>
				<p>
					{ __(
						'On the site you are moving from, install JCORE Siirto, open Tools → Site migration → Send this site, and create a key. Paste it here.',
						'jcore-siirto'
					) }
				</p>
				<p>
					{ __(
						'Connecting and copying do not change this site. Nothing is replaced until you confirm at the end.',
						'jcore-siirto'
					) }
				</p>
				{ last && (
					<Notice
						className="jcore-siirto-previous"
						status="info"
						isDismissible={ false }
					>
						{ sprintf(
							/* translators: 1: source site URL, 2: date and time */
							__(
								'To repeat the migration from %1$s on %2$s, create a new key on that site and paste it here. The same files and options will be selected for you.',
								'jcore-siirto'
							),
							last.source_url,
							formatDate( last.created_at )
						) }
					</Notice>
				) }
				<TextareaControl
					__nextHasNoMarginBottom
					className="jcore-siirto-key"
					label={ __( 'Migration key', 'jcore-siirto' ) }
					value={ key }
					rows={ 4 }
					autoComplete="off"
					spellCheck={ false }
					onChange={ setKey }
				/>
				<div className="jcore-siirto-actions">
					<Button
						variant="primary"
						isBusy={ busy }
						disabled={ busy || ! key.trim() }
						onClick={ () =>
							call( 'connect', { key: key.trim() } )
								.then( () => setKey( '' ) )
								.catch( () => {} )
						}
					>
						{ __( 'Connect', 'jcore-siirto' ) }
					</Button>
				</div>
			</CardBody>
		</Card>
	);
}

function SourceFacts( { source } ) {
	const tables = Object.values( source.tables || {} );
	const dbBytes = tables.reduce( ( sum, table ) => sum + table.bytes, 0 );

	return (
		<dl className="jcore-siirto-facts">
			<dt>{ __( 'Site', 'jcore-siirto' ) }</dt>
			<dd>
				{ source.name } — { source.home }
			</dd>
			<dt>{ __( 'WordPress', 'jcore-siirto' ) }</dt>
			<dd>{ source.wp }</dd>
			<dt>{ __( 'PHP', 'jcore-siirto' ) }</dt>
			<dd>{ source.php }</dd>
			<dt>{ __( 'Database server', 'jcore-siirto' ) }</dt>
			<dd>{ source.db }</dd>
			{ tables.length > 0 && (
				<>
					<dt>{ __( 'Database', 'jcore-siirto' ) }</dt>
					<dd>
						{ sprintf(
							/* translators: 1: number of tables, 2: size */
							__( '%1$d tables, about %2$s', 'jcore-siirto' ),
							tables.length,
							formatBytes( dbBytes )
						) }
					</dd>
				</>
			) }
		</dl>
	);
}

function OptionsCard( props ) {
	const previous = props.job.previous;
	const [ usePrevious, setUsePrevious ] = useState( !! previous );

	// Remount the form when switching, so every choice starts over.
	return (
		<OptionsForm
			key={ usePrevious ? 'previous' : 'defaults' }
			{ ...props }
			previous={ usePrevious ? previous?.options : null }
			notice={
				previous && (
					<Notice
						className="jcore-siirto-previous"
						status="info"
						isDismissible={ false }
					>
						<p>
							{ usePrevious
								? sprintf(
										/* translators: %s: date and time */
										__(
											'The choices from your previous migration from this site, on %s, are selected. Plugins, themes and folders that are new on the source are selected too, unless their whole group was left out last time.',
											'jcore-siirto'
										),
										formatDate( previous.created_at )
								  )
								: __(
										'The default choices are selected.',
										'jcore-siirto'
								  ) }
						</p>
						<Button
							variant="link"
							onClick={ () => setUsePrevious( ! usePrevious ) }
						>
							{ usePrevious
								? __(
										'Start from the defaults instead',
										'jcore-siirto'
								  )
								: __(
										'Use the previous choices',
										'jcore-siirto'
								  ) }
						</Button>
					</Notice>
				)
			}
		/>
	);
}

/**
 * Which top-level names start ticked in a root.
 *
 * @param {string}      root     Root name.
 * @param {string[]}    names    Names the scan found.
 * @param {Object|null} previous Options of an earlier migration to repeat.
 * @return {string[]} Ticked names.
 */
/**
 * What starts ticked in a file group: everything (or nothing, for the
 * opt-in groups), or what the previous migration from this source copied.
 *
 * @param {string}      root     File group.
 * @param {string[]}    names    Its top-level names.
 * @param {Object|null} previous Options of the previous migration.
 * @return {Set<string>} Ticked names.
 */
function initialSelection( root, names, previous ) {
	if ( ! previous ) {
		return new Set( OPT_IN_ROOTS.includes( root ) ? [] : names );
	}
	if ( ! ( previous.roots || [] ).includes( root ) ) {
		return new Set();
	}
	const skipped = new Set( ( previous.skip || {} )[ root ] || [] );
	return new Set( names.filter( ( name ) => ! skipped.has( name ) ) );
}

function OptionsForm( { data, job, call, busy, previous, notice } ) {
	const source = job.source;
	const labels = rootLabels();
	const canFiles = data.checks.files;
	const available = useMemo(
		() => ( canFiles ? source.roots : EMPTY ),
		[ canFiles, source.roots ]
	);
	const entries = useMemo( () => scanEntries( job.scan ), [ job.scan ] );
	const [ selected, setSelected ] = useState( () =>
		Object.fromEntries(
			available.map( ( root ) => [
				root,
				initialSelection(
					root,
					( entries[ root ] || [] ).map( ( entry ) => entry.name ),
					previous
				),
			] )
		)
	);
	const select = useCallback(
		( root, names ) =>
			setSelected( ( current ) => ( { ...current, [ root ]: names } ) ),
		[]
	);
	const roots = available.filter(
		( root ) => ( selected[ root ]?.size || 0 ) > 0
	);
	const { chosenFiles, chosenBytes } = useMemo( () => {
		let files = 0;
		let bytes = 0;
		for ( const root of available ) {
			const ticked = selected[ root ];
			for ( const entry of entries[ root ] || [] ) {
				if ( ticked?.has( entry.name ) ) {
					files += entry.files;
					bytes += entry.bytes;
				}
			}
		}
		return { chosenFiles: files, chosenBytes: bytes };
	}, [ available, entries, selected ] );
	const dbBytes = Object.values( source.tables || {} ).reduce(
		( sum, table ) => sum + table.bytes,
		0
	);
	const [ database, setDatabase ] = useState(
		data.checks.database &&
			source.scopes.includes( 'database' ) &&
			( ! previous || !! previous.database )
	);
	const [ skipExecutables, setSkipExecutables ] = useState(
		previous?.skip_executables ?? true
	);
	const [ skipTransients, setSkipTransients ] = useState(
		previous?.skip_transients ?? true
	);
	const [ reuseFiles, setReuseFiles ] = useState(
		previous?.reuse_files ?? true
	);
	const [ exclude, setExclude ] = useState( () =>
		( previous?.exclude || [] ).join( '\n' )
	);

	return (
		<Card>
			<CardHeader>
				<h2>{ __( 'Choose what to migrate', 'jcore-siirto' ) }</h2>
			</CardHeader>
			<CardBody>
				{ notice }
				<SourceFacts source={ source } />

				{ source.wp !== data.wp_version && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'The two sites run different WordPress versions. That is fine, but WordPress may ask to update the database after the migration.',
							'jcore-siirto'
						) }
					</Notice>
				) }

				<h3>{ __( 'Files', 'jcore-siirto' ) }</h3>
				{ available.length === 0 && (
					<p>
						{ __(
							'Files cannot be migrated: either this site cannot write files, or the key does not allow it.',
							'jcore-siirto'
						) }
					</p>
				) }
				{ available.map( ( root ) => (
					<RootChecklist
						key={ root }
						root={ root }
						label={ labels[ root ] }
						help={
							root === 'vendor'
								? __(
										'Needed when the theme loads packages such as Timber from the vendor folder in the site root. Packages in the source replace the same packages here.',
										'jcore-siirto'
								  )
								: undefined
						}
						entries={ entries[ root ] || EMPTY }
						selected={ selected[ root ] }
						onChange={ select }
					/>
				) ) }
				{ roots.includes( 'vendor' ) && (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: 1: source PHP version, 2: this site's PHP version */
							__(
								'Composer packages are PHP code that will run on this site. Only copy them from a site you trust. They were installed for PHP %1$s; this site runs PHP %2$s, so check that they support it.',
								'jcore-siirto'
							),
							source.php,
							data.php_version
						) }
					</Notice>
				) }
				{ available.length > 0 && (
					<>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Skip PHP and other executable files in uploads and other wp-content files (recommended)',
								'jcore-siirto'
							) }
							help={ __(
								'Media folders should never contain code. Executable files there are a common sign of a hacked site.',
								'jcore-siirto'
							) }
							checked={ skipExecutables }
							onChange={ setSkipExecutables }
						/>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Reuse files this site already has',
								'jcore-siirto'
							) }
							help={ __(
								'Files with the same size and modification time as on the source, such as those copied by an earlier migration, are not downloaded again.',
								'jcore-siirto'
							) }
							checked={ reuseFiles }
							onChange={ setReuseFiles }
						/>
						<TextareaControl
							__nextHasNoMarginBottom
							label={ __(
								'Also skip (one pattern per line)',
								'jcore-siirto'
							) }
							help={ __(
								'Shell patterns matched against e.g. uploads/2019/photo.jpg or the file name: uploads/2015/*, *.zip',
								'jcore-siirto'
							) }
							value={ exclude }
							rows={ 3 }
							onChange={ setExclude }
						/>
					</>
				) }

				<h3>{ __( 'Database', 'jcore-siirto' ) }</h3>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __(
						'Replace this site’s database with the source’s',
						'jcore-siirto'
					) }
					help={ __(
						'Content, settings and users all come from the source. Addresses and paths are rewritten for this site.',
						'jcore-siirto'
					) }
					disabled={
						! data.checks.database ||
						! source.scopes.includes( 'database' )
					}
					checked={ database }
					onChange={ setDatabase }
				/>
				{ database && (
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __(
							'Skip transients (temporary cached data)',
							'jcore-siirto'
						) }
						checked={ skipTransients }
						onChange={ setSkipTransients }
					/>
				) }

				<p className="jcore-siirto-selection">
					<strong>{ __( 'Selected:', 'jcore-siirto' ) }</strong>{ ' ' }
					{ sprintf(
						/* translators: 1: number of files, 2: size of the files */
						_n(
							'%1$s file, %2$s',
							'%1$s files, %2$s',
							chosenFiles,
							'jcore-siirto'
						),
						chosenFiles.toLocaleString(),
						formatBytes( chosenBytes )
					) }
					{ database &&
						' + ' +
							sprintf(
								/* translators: %s: database size */
								__( 'database, about %s', 'jcore-siirto' ),
								formatBytes( dbBytes )
							) }
				</p>
				{ data.checks.free_bytes !== null &&
					chosenBytes + ( database ? dbBytes : 0 ) >
						data.checks.free_bytes * 0.9 && (
						<Notice status="warning" isDismissible={ false }>
							{ sprintf(
								/* translators: %s: free disk space */
								__(
									'This server has only %s of free disk space, which may not be enough. Copied data is kept next to the current site until you clean up.',
									'jcore-siirto'
								),
								formatBytes( data.checks.free_bytes )
							) }
						</Notice>
					) }

				<div className="jcore-siirto-actions">
					<Button
						variant="primary"
						isBusy={ busy }
						disabled={
							busy || ( roots.length === 0 && ! database )
						}
						onClick={ () =>
							call( 'start', {
								roots,
								skip: Object.fromEntries(
									roots.map( ( root ) => [
										root,
										( entries[ root ] || [] )
											.map( ( entry ) => entry.name )
											.filter(
												( name ) =>
													! selected[ root ].has(
														name
													)
											),
									] )
								),
								database,
								skip_executables: skipExecutables,
								skip_transients: skipTransients,
								reuse_files: reuseFiles,
								exclude,
							} ).catch( () => {} )
						}
					>
						{ __( 'Start copying', 'jcore-siirto' ) }
					</Button>
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ () => call( 'cleanup' ).catch( () => {} ) }
					>
						{ __( 'Cancel', 'jcore-siirto' ) }
					</Button>
				</div>
			</CardBody>
		</Card>
	);
}

/**
 * Turns the scan result into sorted entry lists per root.
 *
 * @param {Object|null} scan Root => { name: [ files, bytes, isDir ] }.
 * @return {Object} Root => [ { name, files, bytes, isDir } ], largest first.
 */
function scanEntries( scan ) {
	return Object.fromEntries(
		Object.entries( scan || {} ).map( ( [ root, items ] ) => [
			root,
			Object.entries( items || {} )
				.map( ( [ name, [ files, bytes, isDir ] ] ) => ( {
					name,
					files,
					bytes,
					isDir,
				} ) )
				.sort( ( a, b ) => b.bytes - a.bytes ),
		] )
	);
}

/**
 * A file group's checkbox, with its top-level entries listed below it on
 * request. Rows are only rendered while the list is open, a page at a time.
 *
 * @param {Object}      props          Props.
 * @param {string}      props.root     File group.
 * @param {string}      props.label    Its label.
 * @param {string}      props.help     Help text.
 * @param {Object[]}    props.entries  Its entries, largest first.
 * @param {Set<string>} props.selected Ticked names.
 * @param {Function}    props.onChange Called with the root and the new Set.
 */
const RootChecklist = memo( function RootChecklist( {
	root,
	label,
	help,
	entries,
	selected = EMPTY_SET,
	onChange,
} ) {
	const [ open, setOpen ] = useState( false );
	const [ query, setQuery ] = useState( '' );
	const [ limit, setLimit ] = useState( PAGE );

	const { names, files, bytes } = useMemo(
		() => ( {
			names: entries.map( ( entry ) => entry.name ),
			files: entries.reduce( ( sum, entry ) => sum + entry.files, 0 ),
			bytes: entries.reduce( ( sum, entry ) => sum + entry.bytes, 0 ),
		} ),
		[ entries ]
	);
	const matching = useMemo( () => {
		const needle = query.trim().toLowerCase();
		return needle
			? entries.filter( ( entry ) =>
					entry.name.toLowerCase().includes( needle )
			  )
			: entries;
	}, [ entries, query ] );

	const all = names.length > 0 && selected.size === names.length;
	const some = selected.size > 0 && ! all;

	const toggle = ( name, on ) => {
		const next = new Set( selected );
		if ( on ) {
			next.add( name );
		} else {
			next.delete( name );
		}
		onChange( root, next );
	};
	const setMatching = ( on ) => {
		const next = new Set( selected );
		for ( const entry of matching ) {
			if ( on ) {
				next.add( entry.name );
			} else {
				next.delete( entry.name );
			}
		}
		onChange( root, next );
	};

	return (
		<div className="jcore-siirto-root">
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: 1: file group, 2: size, 3: number of files */
					_n(
						'%1$s — %2$s, %3$s file',
						'%1$s — %2$s, %3$s files',
						files,
						'jcore-siirto'
					),
					label,
					formatBytes( bytes ),
					files.toLocaleString()
				) }
				help={ help }
				checked={ all }
				indeterminate={ some }
				disabled={ names.length === 0 }
				onChange={ ( on ) =>
					onChange( root, new Set( on ? names : [] ) )
				}
			/>
			{ names.length > 1 && (
				<details
					className="jcore-siirto-entries"
					onToggle={ ( event ) => setOpen( event.target.open ) }
				>
					<summary>
						{ sprintf(
							/* translators: 1: selected entries, 2: all entries */
							__( '%1$s of %2$s selected', 'jcore-siirto' ),
							selected.size.toLocaleString(),
							names.length.toLocaleString()
						) }
					</summary>
					{ open && (
						<>
							{ names.length > PAGE && (
								<div className="jcore-siirto-filter">
									<TextControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __(
											'Filter by name',
											'jcore-siirto'
										) }
										value={ query }
										onChange={ ( value ) => {
											setQuery( value );
											setLimit( PAGE );
										} }
									/>
									{ query.trim() !== '' && (
										<p>
											{ sprintf(
												/* translators: %s: number of matching entries */
												_n(
													'%s match',
													'%s matches',
													matching.length,
													'jcore-siirto'
												),
												matching.length.toLocaleString()
											) }{ ' ' }
											<Button
												variant="link"
												disabled={
													matching.length === 0
												}
												onClick={ () =>
													setMatching( true )
												}
											>
												{ __(
													'Select all matches',
													'jcore-siirto'
												) }
											</Button>{ ' ' }
											<Button
												variant="link"
												disabled={
													matching.length === 0
												}
												onClick={ () =>
													setMatching( false )
												}
											>
												{ __(
													'Deselect all matches',
													'jcore-siirto'
												) }
											</Button>
										</p>
									) }
								</div>
							) }
							<ul>
								{ matching.slice( 0, limit ).map( ( entry ) => (
									<EntryRow
										key={ entry.name }
										entry={ entry }
										checked={ selected.has( entry.name ) }
										onToggle={ toggle }
									/>
								) ) }
							</ul>
							{ matching.length > limit && (
								<Button
									variant="secondary"
									onClick={ () =>
										setLimit( ( n ) => n + PAGE )
									}
								>
									{ sprintf(
										/* translators: 1: entries shown, 2: all matching entries */
										__(
											'Show more (%1$s of %2$s shown)',
											'jcore-siirto'
										),
										limit.toLocaleString(),
										matching.length.toLocaleString()
									) }
								</Button>
							) }
						</>
					) }
				</details>
			) }
		</div>
	);
} );

/**
 * One top-level entry of a file group.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.entry    The entry.
 * @param {boolean}  props.checked  Whether it is ticked.
 * @param {Function} props.onToggle Called with its name and the new state.
 */
function EntryRow( { entry, checked, onToggle } ) {
	return (
		<li>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: 1: folder or file name, 2: size, 3: number of files */
					_n(
						'%1$s — %2$s, %3$s file',
						'%1$s — %2$s, %3$s files',
						entry.files,
						'jcore-siirto'
					),
					entry.name + ( entry.isDir ? '/' : '' ),
					formatBytes( entry.bytes ),
					entry.files.toLocaleString()
				) }
				checked={ checked }
				onChange={ ( on ) => onToggle( entry.name, on ) }
			/>
		</li>
	);
}

function ScanningCard( { job, call, busy } ) {
	const labels = rootLabels();
	const totals = job.scan_totals || {};
	const waiting = job.scanning || [];

	return (
		<Card>
			<CardHeader>
				<h2>{ __( 'Scanning the source site…', 'jcore-siirto' ) }</h2>
			</CardHeader>
			<CardBody>
				<p>
					{ __(
						'Counting files and sizes so you can choose what to copy and see how long it will take.',
						'jcore-siirto'
					) }
				</p>
				<dl className="jcore-siirto-facts">
					{ ( job.source?.roots || [] ).map( ( root ) => {
						const [ files, bytes ] = totals[ root ] || [ 0, 0 ];
						const done = ! waiting.includes( root );
						return (
							<Fragment key={ root }>
								<dt>{ labels[ root ] }</dt>
								<dd>
									{ ! done && waiting[ 0 ] !== root
										? __( 'waiting', 'jcore-siirto' )
										: sprintf(
												/* translators: 1: number of files, 2: size */
												__(
													'%1$s files, %2$s',
													'jcore-siirto'
												),
												files.toLocaleString(),
												formatBytes( bytes )
										  ) + ( done ? '' : '…' ) }
								</dd>
							</Fragment>
						);
					} ) }
				</dl>
				{ job.current && (
					<p>
						<code>{ job.current }</code>
					</p>
				) }
				<Spinner />
				<div className="jcore-siirto-actions">
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ () => call( 'cleanup' ).catch( () => {} ) }
					>
						{ __( 'Cancel', 'jcore-siirto' ) }
					</Button>
				</div>
			</CardBody>
		</Card>
	);
}

function ProgressBar( { fraction } ) {
	const percent = Math.round( Math.min( 1, fraction || 0 ) * 1000 ) / 10;

	return (
		<div
			className="jcore-siirto-bar"
			role="progressbar"
			aria-valuemin={ 0 }
			aria-valuemax={ 100 }
			aria-valuenow={ percent }
		>
			<div style={ { width: `${ percent }%` } } />
			<span>{ percent.toFixed( 1 ) } %</span>
		</div>
	);
}

function Stats( { job } ) {
	const stats = job.stats || {};
	const progress = job.progress || {};

	return (
		<dl className="jcore-siirto-facts">
			{ job.options?.roots?.length > 0 && (
				<>
					<dt>{ __( 'Files', 'jcore-siirto' ) }</dt>
					<dd>
						{ sprintf(
							/* translators: 1: files done, 2: files in total, 3: bytes done, 4: bytes in total */
							__( '%1$s of %2$s (%3$s of %4$s)', 'jcore-siirto' ),
							( progress.files_done || 0 ).toLocaleString(),
							( progress.files_total || 0 ).toLocaleString(),
							formatBytes( progress.bytes_done || 0 ),
							formatBytes( progress.bytes_total || 0 )
						) }
					</dd>
				</>
			) }
			{ stats.files_reused > 0 && (
				<>
					<dt>{ __( 'Already here', 'jcore-siirto' ) }</dt>
					<dd>
						{ sprintf(
							/* translators: 1: number of files, 2: their size */
							_n(
								'%1$s file (%2$s), not downloaded again',
								'%1$s files (%2$s), not downloaded again',
								stats.files_reused,
								'jcore-siirto'
							),
							stats.files_reused.toLocaleString(),
							formatBytes( stats.bytes_reused || 0 )
						) }
					</dd>
				</>
			) }
			{ job.options?.database && (
				<>
					<dt>{ __( 'Database', 'jcore-siirto' ) }</dt>
					<dd>
						{ sprintf(
							/* translators: 1: tables done, 2: total tables, 3: rows copied */
							__( '%1$d of %2$d tables, %3$s', 'jcore-siirto' ),
							progress.tables_done || 0,
							progress.tables_total || 0,
							rowsText( stats.rows || 0 )
						) }
					</dd>
				</>
			) }
			{ stats.skipped > 0 && (
				<>
					<dt>{ __( 'Skipped', 'jcore-siirto' ) }</dt>
					<dd>{ stats.skipped.toLocaleString() }</dd>
				</>
			) }
		</dl>
	);
}

function ProgressCard( { job, call, busy, offline, paused, setPaused } ) {
	const cleaning = job.status === 'cleaning';
	const progress = job.progress || {};

	let timing = __( 'Estimating time left…', 'jcore-siirto' );
	if ( progress.eta !== null && progress.eta !== undefined ) {
		timing = sprintf(
			/* translators: 1: time left, 2: transfer speed, 3: time so far */
			__( 'About %1$s left · %2$s/s · %3$s so far', 'jcore-siirto' ),
			formatDuration( progress.eta ),
			formatBytes( progress.bytes_per_s ),
			formatDuration( progress.seconds )
		);
	}

	return (
		<Card>
			<CardHeader>
				<h2>
					{ cleaning
						? __( 'Cleaning up…', 'jcore-siirto' )
						: __( 'Copying…', 'jcore-siirto' ) }
				</h2>
			</CardHeader>
			<CardBody>
				{ ! cleaning && (
					<>
						<p>
							{ __(
								'Keep this page open. If you close it, the copy pauses and continues when you come back.',
								'jcore-siirto'
							) }
						</p>
						<ProgressBar fraction={ progress.fraction } />
						<p className="jcore-siirto-timing">
							{ paused ? __( 'Paused', 'jcore-siirto' ) : timing }
						</p>
						<Stats job={ job } />
						{ job.current && (
							<p>
								<code>{ job.current }</code>
							</p>
						) }
						{ offline && (
							<Notice status="warning" isDismissible={ false }>
								{ __(
									'Lost the connection to this site. Retrying…',
									'jcore-siirto'
								) }
							</Notice>
						) }
						{ job.error && (
							<Notice status="warning" isDismissible={ false }>
								{ sprintf(
									/* translators: %s: error message */
									__(
										'Retrying after an error: %s',
										'jcore-siirto'
									),
									job.error
								) }
							</Notice>
						) }
					</>
				) }
				{ ! paused && <Spinner /> }
				<div className="jcore-siirto-actions">
					{ ! cleaning && (
						<Button
							variant="secondary"
							onClick={ () => setPaused( ! paused ) }
						>
							{ paused
								? __( 'Continue', 'jcore-siirto' )
								: __( 'Pause', 'jcore-siirto' ) }
						</Button>
					) }
					{ ! cleaning && (
						<Button
							variant="tertiary"
							isDestructive
							disabled={ busy }
							onClick={ () => {
								setPaused( true );
								call( 'cleanup' )
									.catch( () => {} )
									.finally( () => setPaused( false ) );
							} }
						>
							{ __(
								'Cancel and delete copied data',
								'jcore-siirto'
							) }
						</Button>
					) }
				</div>
			</CardBody>
		</Card>
	);
}

function FailedCard( { job, call, busy } ) {
	const [ key, setKey ] = useState( '' );

	return (
		<Card>
			<CardHeader>
				<h2>{ __( 'Copying stopped', 'jcore-siirto' ) }</h2>
			</CardHeader>
			<CardBody>
				<Notice status="error" isDismissible={ false }>
					{ job.error }
				</Notice>
				<Stats job={ job } />
				<p>
					{ __(
						'This site has not been changed. You can continue where the copy stopped, or cancel.',
						'jcore-siirto'
					) }
				</p>
				<div className="jcore-siirto-actions">
					<Button
						variant="primary"
						disabled={ busy }
						onClick={ () => call( 'resume' ).catch( () => {} ) }
					>
						{ __( 'Try again', 'jcore-siirto' ) }
					</Button>
					<Button
						variant="tertiary"
						isDestructive
						disabled={ busy }
						onClick={ () => call( 'cleanup' ).catch( () => {} ) }
					>
						{ __(
							'Cancel and delete copied data',
							'jcore-siirto'
						) }
					</Button>
				</div>
				<h3>{ __( 'Continue with a new key', 'jcore-siirto' ) }</h3>
				<p>
					{ sprintf(
						/* translators: %s: source site URL */
						__(
							'If the key has expired or was revoked, create a new key on %s with the same choices and paste it here. Copying continues where it stopped.',
							'jcore-siirto'
						),
						job.source_url
					) }
				</p>
				<TextareaControl
					__nextHasNoMarginBottom
					className="jcore-siirto-key"
					label={ __( 'New migration key', 'jcore-siirto' ) }
					value={ key }
					rows={ 4 }
					autoComplete="off"
					spellCheck={ false }
					onChange={ setKey }
				/>
				<div className="jcore-siirto-actions">
					<Button
						variant="secondary"
						isBusy={ busy }
						disabled={ busy || ! key.trim() }
						onClick={ () =>
							call( 'rekey', { key: key.trim() } )
								.then( () => setKey( '' ) )
								.catch( () => {} )
						}
					>
						{ __( 'Continue with this key', 'jcore-siirto' ) }
					</Button>
				</div>
			</CardBody>
		</Card>
	);
}

function Skipped( { job } ) {
	if ( ! job.skipped?.length ) {
		return null;
	}

	return (
		<details>
			<summary>
				{ sprintf(
					/* translators: %d: number of skipped items */
					__( '%d items were skipped', 'jcore-siirto' ),
					job.stats?.skipped || job.skipped.length
				) }
			</summary>
			<div className="jcore-siirto-skipped">
				<table className="widefat striped">
					<tbody>
						{ job.skipped.map( ( [ what, why ], index ) => (
							<tr key={ index }>
								<td>
									<code>{ what }</code>
								</td>
								<td>{ why }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
		</details>
	);
}

function ConfirmCard( { data, job, call, busy, onDone } ) {
	const [ confirm, setConfirm ] = useState( '' );
	const [ password, setPassword ] = useState( '' );
	const host = data.site.host;
	const retrying = job.status !== 'ready';

	return (
		<Card className="jcore-siirto-danger">
			<CardHeader>
				<h2>
					{ retrying
						? __(
								'Replacing this site did not finish',
								'jcore-siirto'
						  )
						: __( 'Ready to replace this site', 'jcore-siirto' ) }
				</h2>
			</CardHeader>
			<CardBody>
				{ retrying && job.error && (
					<Notice status="error" isDismissible={ false }>
						{ job.error }
					</Notice>
				) }
				<Stats job={ job } />
				<Skipped job={ job } />
				<p>
					{ sprintf(
						/* translators: 1: source site URL, 2: this site's URL */
						__(
							'Everything selected has been copied from %1$s. Completing the migration replaces the matching files and the database of %2$s.',
							'jcore-siirto'
						),
						job.source_url,
						data.site.home
					) }
				</p>
				{ job.options?.database && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'The database includes user accounts. You will be logged out, and must log in with an account from the source site.',
							'jcore-siirto'
						) }
					</Notice>
				) }
				<p>
					{ __(
						'Replaced files and tables are kept until you clean up, so the migration can be rolled back.',
						'jcore-siirto'
					) }
				</p>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ sprintf(
						/* translators: %s: this site's host name */
						__( 'Type %s to confirm', 'jcore-siirto' ),
						host
					) }
					value={ confirm }
					autoComplete="off"
					onChange={ setConfirm }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="password"
					autoComplete="current-password"
					label={ __( 'Your password', 'jcore-siirto' ) }
					value={ password }
					onChange={ setPassword }
				/>
				<div className="jcore-siirto-actions">
					<Button
						variant="primary"
						isDestructive
						isBusy={ busy }
						disabled={
							busy ||
							! password ||
							confirm.trim().toLowerCase() !== host.toLowerCase()
						}
						onClick={ () =>
							call( 'finalize', { confirm, password } )
								.then( onDone )
								.catch( () => {} )
						}
					>
						{ retrying
							? __( 'Try again', 'jcore-siirto' )
							: __( 'Replace this site', 'jcore-siirto' ) }
					</Button>
					{ retrying ? (
						<RollbackButton call={ call } busy={ busy } />
					) : (
						<Button
							variant="tertiary"
							disabled={ busy }
							onClick={ () =>
								call( 'cleanup' ).catch( () => {} )
							}
						>
							{ __(
								'Cancel and delete copied data',
								'jcore-siirto'
							) }
						</Button>
					) }
				</div>
			</CardBody>
		</Card>
	);
}

function RollbackButton( { call, busy } ) {
	const [ open, setOpen ] = useState( false );
	const [ password, setPassword ] = useState( '' );

	if ( ! open ) {
		return (
			<Button
				variant="secondary"
				disabled={ busy }
				onClick={ () => setOpen( true ) }
			>
				{ __( 'Roll back', 'jcore-siirto' ) }
			</Button>
		);
	}

	return (
		<>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="password"
				autoComplete="current-password"
				label={ __( 'Your password', 'jcore-siirto' ) }
				value={ password }
				onChange={ setPassword }
			/>
			<Button
				variant="secondary"
				isBusy={ busy }
				disabled={ busy || ! password }
				onClick={ () =>
					call( 'rollback', { password } ).catch( () => {} )
				}
			>
				{ __( 'Roll back now', 'jcore-siirto' ) }
			</Button>
		</>
	);
}

function AfterCard( { job, call, busy } ) {
	const done = job.status === 'done';

	return (
		<Card>
			<CardHeader>
				<h2>
					{ done
						? __( 'Migration complete', 'jcore-siirto' )
						: __( 'Migration rolled back', 'jcore-siirto' ) }
				</h2>
			</CardHeader>
			<CardBody>
				<Stats job={ job } />
				<Skipped job={ job } />
				<p>
					{ done
						? __(
								'Check the site. If something is wrong, roll back. When you are happy, clean up to delete the previous files and tables; after that, the migration can no longer be rolled back.',
								'jcore-siirto'
						  )
						: __(
								'This site is as it was before. Clean up to delete the copied data.',
								'jcore-siirto'
						  ) }
				</p>
				<div className="jcore-siirto-actions">
					<Button
						variant="primary"
						disabled={ busy }
						onClick={ () => call( 'cleanup' ).catch( () => {} ) }
					>
						{ __( 'Clean up', 'jcore-siirto' ) }
					</Button>
					{ done && <RollbackButton call={ call } busy={ busy } /> }
				</div>
			</CardBody>
		</Card>
	);
}

function Finished( { data } ) {
	return (
		<Card>
			<CardHeader>
				<h2>{ __( 'Migration complete', 'jcore-siirto' ) }</h2>
			</CardHeader>
			<CardBody>
				<p>
					{ __(
						'This site now runs the migrated copy. If the database was migrated, your session has ended: log in with an account from the source site, then return here to check the result and clean up.',
						'jcore-siirto'
					) }
				</p>
				<div className="jcore-siirto-actions">
					<Button variant="primary" href={ data?.login_url }>
						{ __( 'Log in', 'jcore-siirto' ) }
					</Button>
				</div>
			</CardBody>
		</Card>
	);
}
