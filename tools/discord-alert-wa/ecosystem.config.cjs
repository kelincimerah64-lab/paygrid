// pm2: npm run start di bawah ini diganti pm2 start ecosystem.config.cjs
module.exports = {
  apps: [
    {
      name: 'discord-alert-wa',
      script: 'src/index.js',
      autorestart: true,
      restart_delay: 5000,
      max_restarts: 50,
      time: true,
    },
  ],
};
