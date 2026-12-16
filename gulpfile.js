var gulp = require('gulp'),
	rename = require('gulp-rename'),
	prefix = require('gulp-autoprefixer'),
	plumber = require('gulp-plumber'),
	notify = require('gulp-notify'),
	sourcemaps = require('gulp-sourcemaps'),
	wpPot = require('gulp-wp-pot'),
	clean = require('gulp-clean'),
	zip = require('gulp-zip'),
	concat = require('gulp-concat'),
	minify = require('gulp-minify'),
	cleanCSS = require('gulp-clean-css'),
	fs = require('fs'),
	path = require('path'),
	setEnv = require('./scripts/set-env'),
	versionNumber = '';

try {
	const data = fs.readFileSync('wp-crowdfunding.php', 'utf8');
	versionNumber = data.match(/Version:\s*([\d.]+(?:-[a-zA-Z0-9]+)?)/i)?.[1] || '';
	console.log(versionNumber);
} catch (err) {}

const build_name = 'wp-crowdfunding-' + versionNumber + '.zip';

var onError = function (err) {
	notify.onError({
		title: 'Gulp',
		subtitle: 'Failure!',
		message: 'Error: <%= error.message %>',
		sound: 'Basso',
	})(err);
	this.emit('end');
};

gulp.task('makepot', function () {
	return gulp
		.src('**/*.php')
		.pipe(
			plumber({
				errorHandler: onError,
			})
		)
		.pipe(
			wpPot({
				domain: 'wp-crowdfunding',
				package: 'WP Crowdfunding',
			})
		)
		.pipe(gulp.dest('languages/wp-crowdfunding.pot'));
});

gulp.task('pack-js', function () {
	return gulp
		.src(['assets/js/migrate-to-growfund.js', 'assets/js/growfund-migration.js', 'assets/js/crowdfunding-front.js', 'assets/js/crowdfunding.js', 'assets/js/mce-button.js'])
		.pipe(minify({ ext: '.min.js' }))
		.pipe(gulp.dest('assets/js/dist'));
});

gulp.task('minify-css', () => {
	return gulp
		.src(['assets/css/crowdfunding.css', 'assets/css/crowdfunding-front.css', 'assets/css/migrate-to-growfund.css', 'assets/css/migrate-wizard.css', 'assets/css/growfund-housekeeping.css'])
		.pipe(cleanCSS())
		.pipe(gulp.dest('assets/css/dist'));
});

/**
 * Build
 */
gulp.task('clean-zip', function () {
	return gulp
		.src('./wp-crowdfunding.zip', {
			read: false,
			allowEmpty: true,
		})
		.pipe(clean());
});

gulp.task('clean-build', function () {
	return gulp
		.src('./build', {
			read: false,
			allowEmpty: true,
		})
		.pipe(clean());
});

gulp.task('copy', function () {
	return gulp
		.src([
			'./**/*.*',
			'!./build/**',
			'!./assets/**/*.map',
			'!./assets/scss/**',
			'!./assets/.sass-cache',
			'!./node_modules/**',
			'!./**/*.zip',
			'!.github',
			'!./gulpfile.js',
			'!./webpack.config.js',
			'!./webpack.production.config.js',
			'!./reactjs/**',
			'!./scripts/**',
			'!./readme.md',
			'!./README.md',
			'!.DS_Store',
			'!./**/.DS_Store',
			'!./LICENSE.txt',
			'!./package.json',
			'!./package-lock.json',
		])
		.pipe(gulp.dest('build/wp-crowdfunding/'));
});

// Switch the copied plugin to production. The source tree stays 'development'.
gulp.task('set-production-env', function (done) {
	try {
		setEnv('production', 'build/wp-crowdfunding/wp-crowdfunding.php');
		done();
	} catch (err) {
		done(err);
	}
});

gulp.task('make-zip', function () {
	// return gulp.src('./build/**/*.*').pipe(zip('wp-crowdfunding.zip')).pipe(gulp.dest('./'));
	return gulp
		.src('./build/**/*.*')
		.pipe(zip(`${build_name}`))
		.pipe(gulp.dest('./'));
});

// Watch task
gulp.task('watch', function () {
	gulp.watch(['assets/js/*.js', '!assets/js/dist/*.js'], gulp.series('pack-js'));
	gulp.watch(['assets/css/*.css', '!assets/css/dist/*.css'], gulp.series('minify-css'));
});

/**
 * Export tasks
 */
exports.build = gulp.series(
	'clean-zip',
	'clean-build',
	'makepot',
	'pack-js',
	'minify-css',
	'copy',
	'set-production-env',
	'make-zip',
);

/**
 * Default task
 */
gulp.task('default', gulp.series('minify-css', 'pack-js', 'watch'));
